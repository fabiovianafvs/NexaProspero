<?php
declare(strict_types=1);
/**
 * Documento PDF da Lista de Compras (só leitura).
 * - Com fornecedor: "Solicitação de cotação" com o nome do fornecedor e colunas de preço em branco.
 * - Sem fornecedor: "Lista de compras" para imprimir, levar às compras ou mandar a quem for cotar.
 * Nada aqui grava em estoque, financeiro, fiscal ou na própria lista.
 */
require_once __DIR__ . '/compras_pedido_documento.php'; // compras_doc_text (UTF-8 → Windows-1252 do FPDF)

if (!function_exists('compras_lista_doc_columns')) {
    function compras_lista_doc_columns(PDO $pdo, string $table): array {
        static $cache = [];
        if (!isset($cache[$table])) {
            try {
                $s = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
                $s->execute([$table]);
                $cache[$table] = array_flip(array_map('strval', $s->fetchAll(PDO::FETCH_COLUMN)));
            } catch (Throwable $e) {
                $cache[$table] = [];
            }
        }
        return $cache[$table];
    }
}

if (!function_exists('compras_lista_doc_load')) {
    function compras_lista_doc_load(PDO $pdo, int $companyId, int $listaId): array {
        $s = $pdo->prepare('SELECT id,nome,status,created_at FROM compras_listas WHERE id=? AND company_id=?');
        $s->execute([$listaId, $companyId]);
        $lista = $s->fetch(PDO::FETCH_ASSOC);
        if (!$lista) throw new RuntimeException('Lista de compras não encontrada nesta empresa.');

        // Código e unidade do produto: só colunas que existem nesta instalação (mesma regra da tela da lista).
        $pc = compras_lista_doc_columns($pdo, 'produtos');
        $mc = compras_lista_doc_columns($pdo, 'produtos_firebird_map');
        $hasMap = isset($mc['codigo_firebird'], $mc['produto_id'], $mc['company_id']);
        $code = [];
        if (isset($pc['codigo_firebird'])) $code[] = "NULLIF(TRIM(p.codigo_firebird),'')";
        if ($hasMap) $code[] = "NULLIF(TRIM(m.codigo_firebird),'')";
        if (isset($pc['numero_cadastro'])) $code[] = 'CAST(p.numero_cadastro AS CHAR)';
        $code[] = 'CAST(p.id AS CHAR)';
        $unit = "''";
        foreach (['unidade_estoque', 'unidade', 'unit'] as $c) if (isset($pc[$c])) { $unit = "COALESCE(p.`$c`,'')"; break; }
        $bar = "''";
        foreach (['barcode', 'codigo_barras'] as $c) if (isset($pc[$c])) { $bar = "COALESCE(p.`$c`,'')"; break; }
        $join = $hasMap ? ' LEFT JOIN produtos_firebird_map m ON m.company_id=p.company_id AND m.produto_id=p.id ' : '';
        $s = $pdo->prepare('SELECT i.id,i.produto_id,i.quantidade,p.nome,COALESCE(' . implode(',', $code) . ") codigo,$unit unidade,$bar barras
            FROM compras_lista_itens i JOIN produtos p ON p.id=i.produto_id AND p.company_id=i.company_id $join
            WHERE i.lista_id=? AND i.company_id=? ORDER BY p.nome");
        $s->execute([$listaId, $companyId]);
        $itens = $s->fetchAll(PDO::FETCH_ASSOC);

        // Dados da empresa para o fornecedor saber quem pede e como responder.
        $cc = compras_lista_doc_columns($pdo, 'companies');
        $fields = ['name'];
        foreach (['whatsapp', 'phone', 'email'] as $c) if (isset($cc[$c])) $fields[] = $c;
        $s = $pdo->prepare('SELECT ' . implode(',', $fields) . ' FROM companies WHERE id=? LIMIT 1');
        $s->execute([$companyId]);
        $co = $s->fetch(PDO::FETCH_ASSOC) ?: [];
        $empresa = trim((string)($co['name'] ?? '')) ?: 'Nexa Próspero';
        $contato = [];
        $fone = trim((string)($co['whatsapp'] ?? '')) ?: trim((string)($co['phone'] ?? ''));
        if ($fone !== '') $contato[] = 'Telefone/WhatsApp: ' . $fone;
        if (trim((string)($co['email'] ?? '')) !== '') $contato[] = 'E-mail: ' . trim((string)$co['email']);
        return ['lista' => $lista, 'itens' => $itens, 'empresa' => $empresa, 'contato' => implode('  ·  ', $contato)];
    }
}

if (!function_exists('compras_lista_doc_supplier')) {
    /** Fornecedor da cotação pelo nome (a cotação guarda só o nome): e-mail e WhatsApp do cadastro de Pessoas. */
    function compras_lista_doc_supplier(PDO $pdo, int $companyId, string $nome): array {
        $out = ['nome' => $nome, 'email' => '', 'whatsapp' => ''];
        if ($nome === '') return $out;
        $c = compras_lista_doc_columns($pdo, 'finance_people');
        if (!isset($c['name'])) return $out;
        $f = ['id'];
        foreach (['email', 'whatsapp', 'phone'] as $x) if (isset($c[$x])) $f[] = $x;
        $where = 'company_id=? AND name=?' . (isset($c['is_supplier']) ? ' ORDER BY is_supplier DESC' : '');
        try {
            $s = $pdo->prepare('SELECT ' . implode(',', $f) . ' FROM finance_people WHERE ' . $where . ' LIMIT 1');
            $s->execute([$companyId, $nome]);
            $r = $s->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            $r = [];
        }
        $out['email'] = trim((string)($r['email'] ?? ''));
        $out['whatsapp'] = trim((string)($r['whatsapp'] ?? '')) ?: trim((string)($r['phone'] ?? ''));
        return $out;
    }
}

if (!function_exists('compras_lista_doc_qty')) {
    function compras_lista_doc_qty($q): string {
        $q = (float)$q;
        return abs($q - round($q)) < 0.0005 ? number_format($q, 0, ',', '.') : rtrim(rtrim(number_format($q, 3, ',', '.'), '0'), ',');
    }
}

if (!function_exists('compras_lista_doc_texto')) {
    /** Lista em texto (WhatsApp sem anexo). */
    function compras_lista_doc_texto(array $data, string $fornecedor = ''): string {
        $l = $data['lista'];
        $t = ($fornecedor !== '' ? 'SOLICITAÇÃO DE COTAÇÃO' : 'LISTA DE COMPRAS') . ' nº ' . (int)$l['id'] . "\n" . $data['empresa'] . "\n";
        if ($fornecedor !== '') $t .= 'Fornecedor: ' . $fornecedor . "\n";
        $t .= "\n";
        foreach ($data['itens'] as $n => $i) {
            $un = trim((string)$i['unidade']);
            $t .= ($n + 1) . '. ' . trim((string)$i['nome']) . ' — ' . compras_lista_doc_qty($i['quantidade']) . ($un !== '' ? ' ' . $un : '') . "\n";
        }
        if ($fornecedor !== '') $t .= "\nPor favor, informe o preço unitário de cada item, o prazo de entrega, a condição de pagamento e a validade da proposta.";
        return $t;
    }
}

if (!function_exists('compras_lista_doc_fit')) {
    function compras_lista_doc_fit($pdf, string $text, float $w): string {
        if ($pdf->GetStringWidth($text) <= $w) return $text;
        while ($text !== '' && $pdf->GetStringWidth($text . '...') > $w) $text = substr($text, 0, -1);
        return $text . '...';
    }
}

if (!function_exists('compras_lista_doc_pdf')) {
    /** $fornecedor vazio = lista de compras sem fornecedor. */
    function compras_lista_doc_pdf(array $data, string $fornecedor = ''): array {
        $autoloader = __DIR__ . '/../vendor/autoload.php';
        if (!is_file($autoloader)) throw new RuntimeException('Biblioteca PDF indisponível.');
        require_once $autoloader;
        if (!class_exists('NFePHP\\DA\\Legacy\\FPDF\\Fpdf')) throw new RuntimeException('Biblioteca FPDF indisponível.');
        $T = 'compras_doc_text';
        $cot = $fornecedor !== '';
        $l = $data['lista'];
        $pdf = new \NFePHP\DA\Legacy\FPDF\Fpdf('P', 'mm', 'A4');
        $pdf->SetMargins(10, 10, 10);
        $pdf->SetAutoPageBreak(false);
        $pdf->AliasNbPages();
        $W = 190;
        // Colunas: [título, largura, alinhamento]
        $cols = [['', 7, 'C'], ['Código', 22, 'L'], ['Produto', 0, 'L'], ['Un.', 11, 'C'], ['Qtd.', 18, 'R'], ['Preço unit. (R$)', 26, 'R'], ['Total (R$)', 26, 'R']];
        if (!$cot) $cols[0][0] = 'OK';
        $fixed = 0; foreach ($cols as $c) $fixed += $c[1];
        $cols[2][1] = $W - $fixed;
        $footer = static function () use ($pdf, $T) {
            $pdf->SetY(-10);
            $pdf->SetFont('Arial', '', 6.5);
            $pdf->SetTextColor(110, 110, 110);
            $pdf->Cell(95, 4, $T('Página ' . $pdf->PageNo() . ' de {nb}'), 0, 0, 'L');
            $pdf->Cell(95, 4, $T('Emitido por Software Nexa Próspero'), 0, 0, 'R');
            $pdf->SetTextColor(0, 0, 0);
        };
        $header = static function (bool $first, bool $withCols = true) use ($pdf, $T, $data, $l, $cot, $fornecedor, $cols, $W) {
            $pdf->AddPage();
            $pdf->SetFont('Arial', 'B', 11);
            $pdf->Cell(120, 6, compras_lista_doc_fit($pdf, $T($data['empresa']), 120), 0, 0, 'L');
            $pdf->SetFont('Arial', 'B', 11);
            $pdf->Cell(70, 6, $T($cot ? 'SOLICITAÇÃO DE COTAÇÃO' : 'LISTA DE COMPRAS'), 0, 1, 'R');
            $pdf->SetFont('Arial', '', 7.5);
            $pdf->Cell(120, 4, $T($data['contato']), 0, 0, 'L');
            $pdf->Cell(70, 4, $T('Lista nº ' . (int)$l['id'] . '  ·  Emitida em ' . date('d/m/Y H:i')), 0, 1, 'R');
            $pdf->SetDrawColor(30, 64, 120);
            $pdf->SetLineWidth(0.4);
            $pdf->Line(10, $pdf->GetY() + 1, 200, $pdf->GetY() + 1);
            $pdf->SetLineWidth(0.2);
            $pdf->Ln(3);
            if ($first) {
                if ($cot) {
                    $pdf->SetFillColor(240, 245, 252);
                    $pdf->SetFont('Arial', 'B', 10);
                    $pdf->Cell($W, 7, $T('Fornecedor: ' . $fornecedor), 'LTR', 1, 'L', true);
                    $pdf->SetFont('Arial', '', 8);
                    $pdf->MultiCell($W, 4.5, $T('Pedimos a gentileza de informar o preço unitário de cada item, o prazo de entrega, a condição de pagamento e a validade da proposta. Itens não fornecidos podem ficar em branco.'), 'LBR', 'L', true);
                } else {
                    $pdf->SetFont('Arial', '', 8.5);
                    $pdf->Cell($W, 5, $T('Lista: ' . (string)$l['nome'] . '  ·  ' . count($data['itens']) . ' itens'), 0, 1, 'L');
                }
                $pdf->Ln(2);
            }
            $pdf->SetDrawColor(170, 185, 205);
            if (!$withCols) return;
            $pdf->SetFillColor(226, 236, 249);
            $pdf->SetFont('Arial', 'B', 7.5);
            foreach ($cols as $i => $c) $pdf->Cell($c[1], 6, $T($c[0]), 1, $i === count($cols) - 1 ? 1 : 0, $c[2] === 'R' ? 'R' : ($c[2] === 'C' ? 'C' : 'L'), true);
        };
        $header(true);
        $pdf->SetFont('Arial', '', 8);
        $h = 6.2;
        foreach ($data['itens'] as $n => $it) {
            if ($pdf->GetY() + $h > 277) { $footer(); $header(false); $pdf->SetFont('Arial', '', 8); }
            $fill = $n % 2 === 1;
            $pdf->SetFillColor(247, 250, 254);
            $nome = $T(trim((string)$it['nome']));
            $vals = [
                $cot ? (string)($n + 1) : '',
                $T((string)$it['codigo']),
                compras_lista_doc_fit($pdf, $nome, $cols[2][1] - 2),
                $T(mb_substr(trim((string)$it['unidade']), 0, 6)),
                compras_lista_doc_qty($it['quantidade']),
                '',
                '',
            ];
            $y = $pdf->GetY();
            foreach ($cols as $i => $c) $pdf->Cell($c[1], $h, $vals[$i], 1, $i === count($cols) - 1 ? 1 : 0, $c[2], $fill);
            if (!$cot) $pdf->Rect(10 + 2, $y + 1.6, 3, 3); // caixinha para marcar o que já foi comprado
        }
        if (!$data['itens']) { $pdf->SetFont('Arial', 'I', 8); $pdf->Cell($W, 7, $T('Lista sem produtos.'), 1, 1, 'C'); }
        // Total geral em branco para preencher.
        $pdf->SetFont('Arial', 'B', 8);
        $pdf->Cell($W - 26, 6.5, $T('TOTAL GERAL (R$)'), 1, 0, 'R');
        $pdf->Cell(26, 6.5, '', 1, 1, 'R');
        // Campos para preencher à mão.
        $need = $cot ? 32 : 16;
        if ($pdf->GetY() + $need > 280) { $footer(); $header(false, false); }
        $pdf->Ln(4);
        $pdf->SetFont('Arial', '', 8.5);
        $line = static function (array $labels) use ($pdf, $T, $W) {
            $w = $W / count($labels);
            $us = max(0.5, $pdf->GetStringWidth('_'));
            foreach ($labels as $i => $lb) {
                $n = (int)floor(($w - $pdf->GetStringWidth($T($lb . ' ')) - 4) / $us);
                $pdf->Cell($w, 7, $T($lb) . ' ' . str_repeat('_', max(5, $n)), 0, $i === count($labels) - 1 ? 1 : 0, 'L');
            }
        };
        if ($cot) {
            $line(['Prazo de entrega:', 'Condição de pagamento:']);
            $line(['Validade da proposta:', 'Frete:']);
            $line(['Responsável:', 'Data:']);
        } else {
            $line(['Comprado em:', 'Data:']);
            $line(['Observações:']);
        }
        $footer();
        $slug = trim((string)preg_replace('/[^a-z0-9]+/', '_', strtolower((string)(@iconv('UTF-8', 'ASCII//TRANSLIT', $fornecedor) ?: ''))), '_');
        $name = $cot ? 'cotacao_lista_' . (int)$l['id'] . ($slug !== '' ? '_' . substr($slug, 0, 40) : '') . '.pdf' : 'lista_compras_' . (int)$l['id'] . '.pdf';
        return ['filename' => $name, 'mimetype' => 'application/pdf', 'content' => $pdf->Output('', 'S')];
    }
}
