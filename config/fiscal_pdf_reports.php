<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use NFePHP\DA\Legacy\FPDF\Fpdf;

if (!class_exists('NexaFiscalPdf')) {
  class NexaFiscalPdf extends Fpdf {
    public bool $InHeader = false;
    public bool $InFooter = false;
    public string $reportTitle = '';
    public string $companyLine = '';
    public string $periodLine = '';
    public string $seriesLine = '';
    public string $filterLine = '';
    /** Cabeçalho igual ao da tela Relatórios fiscais: ['left1','left2','title','right1','right2','filter']. */
    public array $screenHead = [];

    public static function enc($value): string {
      $text = (string)$value;
      if ($text === '') return '';
      if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        if (is_string($converted)) return $converted;
      }
      return utf8_decode($text);
    }

    public static function short($value, int $limit): string {
      $text = trim((string)$value);
      if ($limit <= 0 || $text === '') return $text;
      if (function_exists('mb_strimwidth')) return mb_strimwidth($text, 0, $limit, '...', 'UTF-8');
      return strlen($text) > $limit ? substr($text, 0, max(0, $limit - 3)) . '...' : $text;
    }

    public function header(): void {
      if ($this->screenHead) { $this->screenHeader(); return; }
      $this->InHeader = true;
      $this->setFont('Helvetica', 'B', 11);
      $this->cell(0, 5, self::enc($this->reportTitle), 0, 1, 'C');
      $this->setFont('Helvetica', '', 7.5);
      if ($this->companyLine !== '') $this->cell(0, 4, self::enc($this->companyLine), 0, 1, 'C');
      if ($this->periodLine !== '') $this->cell(0, 4, self::enc($this->periodLine), 0, 1, 'C');
      if ($this->seriesLine !== '') $this->cell(0, 4, self::enc($this->seriesLine), 0, 1, 'C');
      if ($this->filterLine !== '') $this->cell(0, 4, self::enc($this->filterLine), 0, 1, 'C');
      $this->ln(1.5);
      $this->InHeader = false;
    }

    public function pageHeight(): float { return (float)$this->h; }
    public function lMarginValue(): float { return (float)$this->lMargin; }

    private function screenHeader(): void {
      $this->InHeader = true;
      $h = $this->screenHead;
      $x = $this->lMargin; $w = $this->w - $this->lMargin - $this->rMargin; $y = $this->tMargin;
      $this->setDrawColor(17, 17, 17); $this->setLineWidth(0.5);
      $this->line($x, $y, $x + $w, $y);
      $third = $w / 3.6;
      $this->setXY($x, $y + 1.5); $this->setFont('Helvetica', 'B', 9); $this->cell($third, 4.5, self::enc(self::short((string)($h['left1'] ?? ''), 60)), 0, 2, 'L');
      $this->setFont('Helvetica', '', 7.5); $this->cell($third, 4, self::enc((string)($h['left2'] ?? '')), 0, 0, 'L');
      $this->setXY($x + $third, $y + 2.5); $this->setFont('Helvetica', 'B', 12); $this->cell($w - 2 * $third, 6, self::enc((string)($h['title'] ?? '')), 0, 0, 'C');
      $this->setXY($x + $w - $third, $y + 1.5); $this->setFont('Helvetica', 'B', 9); $this->cell($third, 4.5, self::enc((string)($h['right1'] ?? '')), 0, 2, 'R');
      $this->setFont('Helvetica', '', 7.5); $this->cell($third, 4, self::enc((string)($h['right2'] ?? '')), 0, 0, 'R');
      $this->line($x, $y + 11, $x + $w, $y + 11);
      $this->setLineWidth(0.2);
      $this->setXY($x, $y + 12); $this->setFont('Helvetica', '', 6.8);
      $this->cell($w, 4, self::enc((string)($h['filter'] ?? '')), 0, 1, 'R');
      $this->ln(1);
      $this->setDrawColor(119, 119, 119);
      $this->InHeader = false;
    }

    public function footer(): void {
      if ($this->screenHead) {
        $this->InFooter = true;
        $this->setY(-10);
        $this->setFont('Helvetica', 'I', 6.5);
        $this->cell(0, 4, self::enc('Emitido por Nexa Próspero - ' . date('d/m/Y H:i:s') . ' - Página ' . $this->pageNo() . '/{nb}'), 'T', 0, 'R');
        $this->InFooter = false;
        return;
      }
      $this->InFooter = true;
      $this->setY(-10);
      $this->setFont('Helvetica', 'I', 6.5);
      $this->cell(0, 4, self::enc('Emitido em ' . date('d/m/Y H:i') . ' - Página ' . $this->pageNo() . '/{nb}'), 0, 0, 'R');
      $this->InFooter = false;
    }
  }
}

if (!function_exists('nexa_pdf_money')) {
  function nexa_pdf_money($value): string { return number_format((float)$value, 2, ',', '.'); }
}
if (!function_exists('nexa_pdf_qty')) {
  function nexa_pdf_qty($value): string { return rtrim(rtrim(number_format((float)$value, 4, ',', '.'), '0'), ','); }
}
if (!function_exists('nexa_pdf_doc_label')) {
  function nexa_pdf_doc_label(string $model): string { return $model === '55' ? 'NF-e' : ($model === '65' ? 'NFC-e' : ($model === 'NFSE' ? 'NFS-e' : 'Documento')); }
}
if (!function_exists('nexa_pdf_company_line')) {
  function nexa_pdf_company_line(array $identity): string {
    $parts = [trim((string)($identity['name'] ?? 'Empresa'))];
    $cnpj = preg_replace('/\D+/', '', (string)($identity['cnpj'] ?? '')) ?: '';
    if ($cnpj !== '') $parts[] = 'CNPJ ' . $cnpj;
    if (trim((string)($identity['ie'] ?? '')) !== '') $parts[] = 'IE ' . trim((string)$identity['ie']);
    $cityUf = trim(trim((string)($identity['city'] ?? '')) . '/' . trim((string)($identity['uf'] ?? '')), '/');
    if ($cityUf !== '') $parts[] = $cityUf;
    return implode(' - ', $parts);
  }
}
if (!function_exists('nexa_pdf_base')) {
  function nexa_pdf_base(array $data, string $title, string $orientation = 'P'): NexaFiscalPdf {
    $pdf = new NexaFiscalPdf($orientation, 'mm', 'A4');
    $pdf->setMargins(8, 8, 8);
    $pdf->setAutoPageBreak(true, 13);
    $pdf->aliasNbPages();
    $pdf->reportTitle = $title;
    $pdf->companyLine = nexa_pdf_company_line((array)($data['identity'] ?? []));
    $pdf->periodLine = 'Período: ' . date('d/m/Y', strtotime((string)$data['ini'])) . ' a ' . date('d/m/Y', strtotime((string)$data['fim']));
    $model = (string)($data['model'] ?? '');
    $pdf->seriesLine = 'Documento: ' . ($model === '55' ? 'NF-e' : ($model === '65' ? 'NFC-e' : ($model === 'NFSE' ? 'NFS-e (notas de serviço)' : 'NF-e e NFC-e'))) . ' - Série: ' . ((string)($data['series'] ?? '') !== '' ? (string)$data['series'] : 'Todas');
    $pdf->setTitle(NexaFiscalPdf::enc($title));
    $pdf->setAuthor(NexaFiscalPdf::enc((string)(($data['identity']['name'] ?? 'Nexa Próspero'))));
    return $pdf;
  }
}
if (!function_exists('nexa_pdf_table_header')) {
  function nexa_pdf_table_header(Fpdf $pdf, array $columns, float $height = 5.3, float $fontSize = 6.8): void {
    $pdf->setFont('Helvetica', 'B', $fontSize);
    foreach ($columns as $col) {
      $pdf->cell((float)$col['w'], $height, NexaFiscalPdf::enc((string)$col['label']), 1, 0, (string)($col['align'] ?? 'C'));
    }
    $pdf->ln();
  }
}
if (!function_exists('nexa_pdf_table_row')) {
  function nexa_pdf_table_row(Fpdf $pdf, array $columns, array $values, float $height = 4.8, float $fontSize = 6.7): void {
    $pdf->setFont('Helvetica', '', $fontSize);
    foreach ($columns as $idx => $col) {
      $text = NexaFiscalPdf::short((string)($values[$idx] ?? ''), (int)($col['chars'] ?? 40));
      $pdf->cell((float)$col['w'], $height, NexaFiscalPdf::enc($text), 1, 0, (string)($col['align'] ?? 'L'));
    }
    $pdf->ln();
  }
}
if (!function_exists('nexa_pdf_need_page')) {
  function nexa_pdf_need_page(NexaFiscalPdf $pdf, float $needed, array $columns, string $orientation = '', float $headerHeight = 5.5, float $headerFont = 6.8): void {
    $limit = $pdf->pageHeight() - 15;
    if ($pdf->getY() + $needed <= $limit) return;
    $pdf->addPage($orientation);
    nexa_pdf_table_header($pdf, $columns, $headerHeight, $headerFont);
  }
}

/* ===== Relatórios do fechamento no MESMO leiaute da tela Relatórios fiscais > Documentos fiscais ===== */
if (!function_exists('nexa_pdf_screen_base')) {
  /** PDF A4 deitado com o cabeçalho da tela (empresa | título | período e cidade) e a linha de filtros. */
  function nexa_pdf_screen_base(array $data, string $title, string $situation, int $docCount): NexaFiscalPdf {
    $pdf = new NexaFiscalPdf('L', 'mm', 'A4');
    $pdf->setMargins(8, 8, 8);
    $pdf->setAutoPageBreak(true, 13);
    $pdf->aliasNbPages();
    $id = (array)($data['identity'] ?? []);
    $model = (string)($data['model'] ?? '');
    $type = $model === '55' ? 'NF-e' : ($model === '65' ? 'NFC-e' : ($model === 'NFSE' ? 'NFS-e' : 'NF-e e NFC-e'));
    $series = (string)($data['series'] ?? '');
    $city = trim((string)($id['city'] ?? ''));
    $uf = trim((string)($id['uf'] ?? ''));
    $pdf->screenHead = [
      'left1' => (string)($id['name'] ?? ''),
      'left2' => 'CNPJ: ' . ((string)($id['cnpj'] ?? '') ?: '-') . '   IE: ' . ((string)($id['ie'] ?? '') ?: '-'),
      'title' => $title,
      'right1' => 'Período: ' . date('d/m/Y', strtotime((string)$data['ini'])) . ' - ' . date('d/m/Y', strtotime((string)$data['fim'])),
      'right2' => trim($city . ($uf !== '' ? ' / ' . $uf : '')),
      'filter' => 'Tipo: ' . $type . '    Série: ' . ($series !== '' ? $series : 'Todas') . '    Situação: ' . $situation
        . ((string)($data['destino'] ?? '') !== '' && function_exists('fiscal_doc_report_destino_options') ? '    Destino: ' . mb_strtoupper((string)(fiscal_doc_report_destino_options()[(string)$data['destino']] ?? ''), 'UTF-8') : '')
        . ((string)($data['uf'] ?? '') !== '' ? '    UF: ' . (string)$data['uf'] : '')
        . '    Documentos: ' . $docCount,
    ];
    $pdf->setTitle(NexaFiscalPdf::enc($title));
    $pdf->setAuthor(NexaFiscalPdf::enc((string)($id['name'] ?? 'Nexa Próspero')));
    $pdf->addPage();
    return $pdf;
  }
}
if (!function_exists('nexa_pdf_status_message')) {
  /** Mesma mensagem da coluna Situação da tela. */
  function nexa_pdf_status_message(array $doc): string {
    $status = strtoupper(trim((string)($doc['status'] ?? '')));
    $message = trim((string)($doc['sefaz_status_message'] ?? ''));
    if ($status === 'CANCELADA') return 'CANCELADA' . ($message !== '' ? ' - ' . $message : '');
    if ($message !== '') return $message;
    return 'Autorizado o uso da ' . nexa_pdf_doc_label((string)($doc['model'] ?? ''));
  }
}
if (!function_exists('nexa_pdf_city_label')) {
  function nexa_pdf_city_label(array $doc): string {
    $city = trim((string)($doc['recipient_city'] ?? ''));
    $uf = strtoupper(trim((string)($doc['recipient_uf'] ?? '')));
    return trim($city . ($uf !== '' ? ($city !== '' ? '/' : '') . $uf : ''));
  }
}
if (!function_exists('nexa_pdf_wrap')) {
  /** Quebra o texto em linhas que cabem na largura $w (fonte atual). */
  function nexa_pdf_wrap(Fpdf $pdf, string $text, float $w): array {
    $text = NexaFiscalPdf::enc($text);
    $max = max(1.0, $w - 2.0);
    $lines = []; $cur = '';
    foreach (preg_split('/\s+/', trim($text)) ?: [] as $word) {
      $try = $cur === '' ? $word : $cur . ' ' . $word;
      if ($pdf->getStringWidth($try) <= $max) { $cur = $try; continue; }
      if ($cur !== '') $lines[] = $cur;
      while ($pdf->getStringWidth($word) > $max && strlen($word) > 1) {
        $cut = strlen($word);
        while ($cut > 1 && $pdf->getStringWidth(substr($word, 0, $cut)) > $max) $cut--;
        $lines[] = substr($word, 0, $cut); $word = substr($word, $cut);
      }
      $cur = $word;
    }
    if ($cur !== '' || !$lines) $lines[] = $cur;
    return $lines;
  }
}
if (!function_exists('nexa_pdf_grid_row')) {
  /**
   * Linha de tabela com bordas, quebrando o texto das colunas com 'wrap' (como na tela).
   * $opt: font, size, style, line (altura da linha), fill [r,g,b], text [r,g,b], span (lista de [início, quantidade]).
   */
  function nexa_pdf_grid_row(NexaFiscalPdf $pdf, array $cols, array $values, array $opt = [], ?callable $onNewPage = null): void {
    $size = (float)($opt['size'] ?? 7); $style = (string)($opt['style'] ?? ''); $lh = (float)($opt['line'] ?? 3.6);
    $pdf->setFont('Helvetica', $style, $size);
    // Junta colunas mescladas (colspan).
    $cells = []; $i = 0; $vi = 0; $n = count($cols);
    $spans = (array)($opt['span'] ?? []);
    while ($i < $n) {
      $span = 1;
      foreach ($spans as $sp) if ((int)$sp[0] === $i) $span = (int)$sp[1];
      $w = 0.0; for ($k = $i; $k < $i + $span; $k++) $w += (float)$cols[$k]['w'];
      $cells[] = ['w' => $w, 'align' => (string)($cols[$i + $span - 1]['align'] ?? 'L'), 'wrap' => $span === 1 && !empty($cols[$i]['wrap']), 'text' => (string)($values[$vi] ?? '')];
      $i += $span; $vi++;
    }
    $lines = 1; $wrapped = [];
    foreach ($cells as $ci => $c) {
      $wrapped[$ci] = $c['wrap'] ? nexa_pdf_wrap($pdf, $c['text'], $c['w']) : [NexaFiscalPdf::enc($c['text'])];
      $lines = max($lines, count($wrapped[$ci]));
    }
    $h = $lines * $lh + 1.4;
    if ($pdf->getY() + $h > $pdf->pageHeight() - 13) { $pdf->addPage(); if ($onNewPage) $onNewPage(); $pdf->setFont('Helvetica', $style, $size); }
    $x = $pdf->getX(); $y = $pdf->getY();
    if (!empty($opt['fill'])) $pdf->setFillColor(...$opt['fill']);
    if (!empty($opt['text'])) $pdf->setTextColor(...$opt['text']);
    foreach ($cells as $ci => $c) {
      $pdf->rect($x, $y, $c['w'], $h, !empty($opt['fill']) ? 'DF' : 'D');
      foreach ($wrapped[$ci] as $li => $txt) {
        if (!$c['wrap']) { while ($txt !== '' && $pdf->getStringWidth($txt) > $c['w'] - 1.5) $txt = substr($txt, 0, -1); }
        $pdf->setXY($x, $y + 0.7 + $li * $lh);
        $pdf->cell($c['w'], $lh, $txt, 0, 0, $c['align']);
      }
      $x += $c['w'];
    }
    if (!empty($opt['text'])) $pdf->setTextColor(0, 0, 0);
    $pdf->setXY($pdf->lMarginValue(), $y + $h);
  }
}
if (!function_exists('nexa_pdf_grid_header')) {
  function nexa_pdf_grid_header(NexaFiscalPdf $pdf, array $cols, float $size = 7): void {
    $labels = array_map(static fn($c) => (string)$c['label'], $cols);
    nexa_pdf_grid_row($pdf, $cols, $labels, ['style' => 'B', 'size' => $size, 'fill' => [229, 231, 235]]);
  }
}

if (!function_exists('fiscal_pdf_screen_doc_columns')) {
  /** Colunas da Relação de documentos fiscais da tela (A4 deitado, 281 mm). */
  function fiscal_pdf_screen_doc_columns(): array {
    return [
      ['label'=>'Data','w'=>29,'align'=>'L'],
      ['label'=>'Tipo','w'=>13,'align'=>'L'],
      ['label'=>'Nº','w'=>16,'align'=>'L'],
      ['label'=>'Modelo','w'=>13,'align'=>'L'],
      ['label'=>'Série','w'=>11,'align'=>'L'],
      ['label'=>'Cliente','w'=>84,'align'=>'L','wrap'=>true],
      ['label'=>'Cidade/UF','w'=>38,'align'=>'L','wrap'=>true],
      ['label'=>'Situação','w'=>53,'align'=>'L','wrap'=>true],
      ['label'=>'Total NF','w'=>24,'align'=>'R'],
    ];
  }
}
if (!function_exists('fiscal_pdf_screen_doc_values')) {
  function fiscal_pdf_screen_doc_values(array $doc, bool $currency): array {
    $date = (string)($doc['issue_datetime'] ?? $doc['created_at'] ?? '');
    return [
      $date !== '' ? date('d/m/Y H:i:s', strtotime($date)) : '',
      nexa_pdf_doc_label((string)($doc['model'] ?? '')),
      (string)($doc['number'] ?? ''),
      (string)($doc['model'] ?? ''),
      (string)($doc['series'] ?? ''),
      trim((string)($doc['recipient_name'] ?? '')) ?: 'CONSUMIDOR FINAL',
      nexa_pdf_city_label($doc),
      nexa_pdf_status_message($doc),
      ($currency ? 'R$ ' : '') . nexa_pdf_money($doc['total_document'] ?? 0),
    ];
  }
}

if (!function_exists('fiscal_pdf_documents')) {
  /** Relação de Documentos Fiscais (Saídas) — igual à tela: autorizadas e canceladas, com os dois totais. */
  function fiscal_pdf_documents(array $data): string {
    $docs = (array)($data['documents'] ?? []);
    $sf = (string)($data['status_filter'] ?? '');
    $pdf = nexa_pdf_screen_base($data, 'Relação de Documentos Fiscais (Saídas)', $sf !== '' ? $sf : 'AUTORIZADAS E CANCELADAS', count($docs));
    $cols = fiscal_pdf_screen_doc_columns();
    $head = static function() use ($pdf, $cols): void { nexa_pdf_grid_header($pdf, $cols); };
    $head();
    if (!$docs) nexa_pdf_grid_row($pdf, [['w'=>281,'align'=>'C']], ['Nenhum documento fiscal encontrado.']);
    foreach ($docs as $doc) {
      $canceled = strtoupper((string)($doc['status'] ?? '')) === 'CANCELADA';
      nexa_pdf_grid_row($pdf, $cols, fiscal_pdf_screen_doc_values($doc, true), $canceled ? ['fill'=>[255,241,242],'text'=>[153,27,27]] : [], $head);
    }
    $t = (array)($data['totals'] ?? []);
    $spanCols = array_merge([['w'=>257,'align'=>'R']], [['w'=>24,'align'=>'R']]);
    nexa_pdf_grid_row($pdf, $spanCols, ['TOTAL AUTORIZADAS (' . (int)($t['authorized_count'] ?? 0) . '):', 'R$ ' . nexa_pdf_money($t['documents'] ?? 0)], ['style'=>'B','fill'=>[229,231,235]], $head);
    nexa_pdf_grid_row($pdf, $spanCols, ['TOTAL CANCELADAS — INFORMATIVO (' . (int)($t['cancelled_count'] ?? 0) . '):', 'R$ ' . nexa_pdf_money($t['cancelled'] ?? 0)], ['style'=>'B','fill'=>[229,231,235]], $head);
    return (string)$pdf->output('', 'S');
  }
}

if (!function_exists('fiscal_pdf_nfse')) {
  /** Relação de NFS-e do período (A4 deitado): tomador, cidade, situação, serviços, ISS e total. */
  function fiscal_pdf_nfse(array $data): string {
    $sf = (string)($data['status_filter'] ?? '');
    $pdf = nexa_pdf_screen_base($data, 'Relação de NFS-e (Serviços)', $sf !== '' ? $sf : 'AUTORIZADAS E CANCELADAS', count((array)($data['documents'] ?? [])));
    $columns = [
      ['label'=>'Data','w'=>18,'chars'=>10,'align'=>'C'],
      ['label'=>'Nº NFS-e','w'=>20,'chars'=>15,'align'=>'R'],
      ['label'=>'DPS série/nº','w'=>24,'chars'=>18,'align'=>'C'],
      ['label'=>'Tomador','w'=>68,'chars'=>50],
      ['label'=>'CPF/CNPJ','w'=>28,'chars'=>18],
      ['label'=>'Cidade/UF','w'=>36,'chars'=>26],
      ['label'=>'Situação','w'=>21,'chars'=>12,'align'=>'C'],
      ['label'=>'Serviços','w'=>20,'chars'=>14,'align'=>'R'],
      ['label'=>'ISS','w'=>17,'chars'=>12,'align'=>'R'],
      ['label'=>'Retido','w'=>12,'chars'=>4,'align'=>'C'],
      ['label'=>'Total','w'=>17,'chars'=>14,'align'=>'R'],
    ];
    nexa_pdf_table_header($pdf, $columns);
    foreach ((array)($data['documents'] ?? []) as $doc) {
      nexa_pdf_need_page($pdf, 5, $columns, 'L');
      $date = (string)($doc['issue_datetime'] ?? $doc['created_at'] ?? '');
      $city = trim((string)($doc['recipient_city'] ?? ''));
      $uf = strtoupper(trim((string)($doc['recipient_uf'] ?? '')));
      nexa_pdf_table_row($pdf, $columns, [
        $date !== '' ? date('d/m/Y', strtotime($date)) : '',
        ltrim((string)($doc['nfse_number'] ?? ''), '0'),
        ltrim((string)($doc['series'] ?? ''), '0') . '/' . (string)($doc['number'] ?? ''),
        (string)($doc['recipient_name'] ?? '') !== '' ? (string)$doc['recipient_name'] : 'TOMADOR NÃO IDENTIFICADO',
        (string)($doc['recipient_document'] ?? ''),
        trim($city . ($uf !== '' ? ($city !== '' ? '/' : '') . $uf : '')),
        strtoupper((string)($doc['status'] ?? '')),
        nexa_pdf_money($doc['total_products'] ?? 0),
        nexa_pdf_money($doc['iss_value'] ?? 0),
        !empty($doc['iss_withheld']) ? 'Sim' : 'Não',
        nexa_pdf_money($doc['total_document'] ?? 0),
      ]);
    }
    $t = (array)($data['totals'] ?? []);
    $pdf->ln(2);
    $pdf->setFont('Helvetica', 'B', 8);
    $pdf->cell(0, 5, NexaFiscalPdf::enc('Autorizadas: ' . (int)($t['authorized'] ?? 0) . ' | Serviços: R$ ' . nexa_pdf_money($t['services'] ?? 0) . ' | ISS: R$ ' . nexa_pdf_money($t['iss'] ?? 0) . ' (retido pelo tomador: R$ ' . nexa_pdf_money($t['iss_withheld'] ?? 0) . ') | Total: R$ ' . nexa_pdf_money($t['total'] ?? 0)), 0, 1, 'R');
    $pdf->cell(0, 5, NexaFiscalPdf::enc('Canceladas: ' . (int)($t['cancelled'] ?? 0) . ' | R$ ' . nexa_pdf_money($t['cancelled_total'] ?? 0) . ' (informativo)'), 0, 1, 'R');
    if (!(array)($data['documents'] ?? [])) { $pdf->ln(4); $pdf->setFont('Helvetica', '', 9); $pdf->cell(0, 6, NexaFiscalPdf::enc('Nenhuma NFS-e autorizada ou cancelada no período.'), 0, 1, 'C'); }
    return (string)$pdf->output('', 'S');
  }
}

if (!function_exists('fiscal_pdf_cfop')) {
  /** Relação de Documentos Fiscais Agrupados por CFOP (Saídas) — igual à tela: documento + linhas de CFOP + TOTAIS GERAIS. */
  function fiscal_pdf_cfop(array $data): string {
    $docs = array_values(array_filter((array)($data['documents'] ?? []), static fn($d) => strtoupper((string)($d['status'] ?? '')) === 'AUTORIZADA'));
    $pdf = nexa_pdf_screen_base($data, 'Relação de Documentos Fiscais Agrupados por CFOP (Saídas)', 'AUTORIZADA', count($docs));
    $cols = fiscal_pdf_screen_doc_columns();
    $cols[2]['label'] = 'Nº NF';
    $head = static function() use ($pdf, $cols): void { nexa_pdf_grid_header($pdf, $cols); };
    $head();
    if (!$docs) nexa_pdf_grid_row($pdf, [['w'=>281,'align'=>'C']], ['Nenhum documento autorizado encontrado.']);
    foreach ($docs as $doc) {
      nexa_pdf_grid_row($pdf, $cols, fiscal_pdf_screen_doc_values($doc, false), [], $head);
      foreach ((array)(($data['doc_cfop'] ?? [])[(int)($doc['id'] ?? 0)] ?? []) as $cfop => $value) {
        // Linha do CFOP: vazio | "CFOP: x" (Tipo+Nº) | "TOTAL:" (Modelo..Situação) | valor
        nexa_pdf_grid_row($pdf, $cols, ['', 'CFOP: ' . $cfop, 'TOTAL:', nexa_pdf_money($value)], ['fill'=>[229,231,235],'span'=>[[1,2],[3,5]],'style'=>'B'], $head);
      }
    }
    // Quadro TOTAIS GERAIS à direita.
    $general = (array)($data['cfop_general'] ?? []);
    $need = (count($general) + 2) * 6 + 4;
    if ($pdf->getY() + $need > $pdf->pageHeight() - 13) $pdf->addPage();
    $pdf->ln(3);
    $bw = 130; $bx = $pdf->w - 8 - $bw;
    $pdf->setX($bx); $pdf->setFont('Helvetica', 'B', 9); $pdf->setFillColor(209, 213, 219);
    $pdf->cell($bw, 6, NexaFiscalPdf::enc('TOTAIS GERAIS'), 0, 1, 'C', true);
    $pdf->setFillColor(229, 231, 235);
    foreach ($general as $cfop => $value) {
      $pdf->ln(0.8); $pdf->setX($bx); $pdf->setFont('Helvetica', '', 8.5);
      $pdf->cell($bw / 2, 5.5, NexaFiscalPdf::enc('CFOP: ' . $cfop), 0, 0, 'L', true);
      $pdf->cell($bw / 2, 5.5, NexaFiscalPdf::enc('TOTAL: ' . nexa_pdf_money($value)), 0, 1, 'R', true);
    }
    $pdf->ln(0.8); $pdf->setX($bx); $pdf->setFont('Helvetica', 'B', 10);
    $pdf->cell($bw / 2, 6.5, NexaFiscalPdf::enc('TOTAL DOCUMENTOS:'), 'T', 0, 'L');
    $pdf->cell($bw / 2, 6.5, NexaFiscalPdf::enc('R$ ' . nexa_pdf_money((float)($data['totals']['documents'] ?? 0))), 'T', 1, 'R');
    return (string)$pdf->output('', 'S');
  }
}

if (!function_exists('fiscal_pdf_cfop_payment')) {
  /** Relatório por Período (CFOP e forma de pagamento) — igual à tela: um quadro por dia com Total do Dia + Resumo e Total Geral. */
  function fiscal_pdf_cfop_payment(array $data): string {
    $model = (string)($data['model'] ?? '');
    $type = $model === '55' ? 'NF-e' : ($model === '65' ? 'NFC-e' : 'NF-e e NFC-e');
    $authorized = count(array_filter((array)($data['documents'] ?? []), static fn($d) => strtoupper((string)($d['status'] ?? '')) === 'AUTORIZADA'));
    $pdf = nexa_pdf_screen_base($data, 'Relatório de ' . $type . ' por Período', 'AUTORIZADA', $authorized);
    $money = ['total','dinheiro','pix','cheque','cartao','prazo','outros'];
    $mk = static function(string $first): array {
      return [
        ['label'=>$first,'w'=>40,'align'=>'L'], ['label'=>'Série','w'=>9,'align'=>'L'], ['label'=>'CFOP','w'=>11,'align'=>'L'],
        ['label'=>'CST','w'=>9,'align'=>'L'], ['label'=>'CSOSN','w'=>11,'align'=>'L'],
        ['label'=>'Total','w'=>18,'align'=>'R'], ['label'=>'Dinheiro','w'=>16,'align'=>'R'], ['label'=>'Pix','w'=>16,'align'=>'R'],
        ['label'=>'Cheque','w'=>15,'align'=>'R'], ['label'=>'Cartão','w'=>16,'align'=>'R'], ['label'=>'Prazo','w'=>16,'align'=>'R'],
        ['label'=>'Outros','w'=>15,'align'=>'R'], ['label'=>'% ICMS','w'=>11,'align'=>'R'], ['label'=>'B. ICMS','w'=>17,'align'=>'R'],
        ['label'=>'Vlr. ICMS','w'=>15,'align'=>'R'], ['label'=>'% ST','w'=>10,'align'=>'R'], ['label'=>'B. ICMS ST','w'=>17,'align'=>'R'],
        ['label'=>'Vlr. ICMS ST','w'=>19,'align'=>'R'],
      ];
    };
    $rowValues = static function(string $first, array $r) use ($money): array {
      $v = [$first, (string)($r['series'] ?? ''), (string)($r['cfop'] ?? ''), (string)($r['cst'] ?? ''), (string)($r['csosn'] ?? '')];
      foreach ($money as $f) $v[] = nexa_pdf_money($r[$f] ?? 0);
      foreach (['icms_rate','icms_base','icms_amount','st_rate','st_base','st_amount'] as $f) $v[] = nexa_pdf_money($r[$f] ?? 0);
      return $v;
    };
    $totalValues = static function(string $label, array $t) use ($money): array {
      $v = [$label];
      foreach ($money as $f) $v[] = nexa_pdf_money($t[$f] ?? 0);
      return array_merge($v, ['', nexa_pdf_money($t['icms_base'] ?? 0), nexa_pdf_money($t['icms_amount'] ?? 0), '', nexa_pdf_money($t['st_base'] ?? 0), nexa_pdf_money($t['st_amount'] ?? 0)]);
    };
    $opt = ['size'=>6.3,'line'=>3.2];
    $dayRows = (array)($data['day_rows'] ?? []);
    if (!$dayRows) { $pdf->setFont('Helvetica', '', 9); $pdf->cell(0, 8, NexaFiscalPdf::enc('Nenhum documento autorizado encontrado.'), 0, 1, 'C'); }
    $cols = $mk('Documento');
    foreach ($dayRows as $date => $rows) {
      if ($pdf->getY() + 18 > $pdf->pageHeight() - 13) $pdf->addPage();
      $pdf->ln(1.5); $pdf->setFont('Helvetica', 'B', 8.5);
      $pdf->cell(0, 5, NexaFiscalPdf::enc(date('d/m/Y', strtotime((string)$date))), 0, 1, 'L');
      $head = static function() use ($pdf, $cols): void { nexa_pdf_grid_header($pdf, $cols, 6.3); };
      $head();
      $dayTotal = [];
      foreach ((array)$rows as $r) {
        $min = (int)($r['number_min'] ?? 0); $max = (int)($r['number_max'] ?? 0);
        nexa_pdf_grid_row($pdf, $cols, $rowValues(nexa_pdf_doc_label((string)($r['model'] ?? '')) . ' ' . ($min === $max ? (string)$min : $min . ' - ' . $max), $r), $opt, $head);
        foreach (array_merge($money, ['icms_base','icms_amount','st_base','st_amount']) as $f) $dayTotal[$f] = (float)($dayTotal[$f] ?? 0) + (float)($r[$f] ?? 0);
      }
      nexa_pdf_grid_row($pdf, $cols, $totalValues('Total do Dia ==>>', $dayTotal), $opt + ['style'=>'B','fill'=>[229,231,235],'span'=>[[0,5]]], $head);
    }
    if ($dayRows) {
      $sCols = $mk('Tipo');
      if ($pdf->getY() + 25 > $pdf->pageHeight() - 13) $pdf->addPage();
      $pdf->ln(4);
      $sHead = static function() use ($pdf, $sCols): void {
        nexa_pdf_grid_row($pdf, [['w'=>281,'align'=>'C']], ['Resumo/Total por Período, Tipo, Série e CFOP'], ['style'=>'B','size'=>7.5,'fill'=>[17,17,17],'text'=>[255,255,255]]);
        nexa_pdf_grid_header($pdf, $sCols, 6.3);
      };
      $sHead();
      foreach ((array)($data['summary_rows'] ?? []) as $r) nexa_pdf_grid_row($pdf, $sCols, $rowValues(nexa_pdf_doc_label((string)($r['model'] ?? '')), $r), $opt, $sHead);
      nexa_pdf_grid_row($pdf, $sCols, $totalValues('Total Geral ==>>', (array)($data['payment_totals'] ?? [])), $opt + ['style'=>'B','fill'=>[229,231,235],'span'=>[[0,5]]], $sHead);
    }
    return (string)$pdf->output('', 'S');
  }
}

if (!function_exists('nexa_inventory_report_summary')) {
  /** @return array<int,array{group:string,code:string,count:int,qty:float,value:float}> */
  function nexa_inventory_report_summary(array $items): array {
    $summary = [];
    $add = static function(array &$target, string $group, string $code, float $qty, float $value): void {
      $code = trim($code) !== '' ? trim($code) : 'SEM CÓDIGO';
      $key = $group . '|' . $code;
      if (!isset($target[$key])) $target[$key] = ['group'=>$group,'code'=>$code,'count'=>0,'qty'=>0.0,'value'=>0.0];
      $target[$key]['count']++;
      $target[$key]['qty'] += $qty;
      $target[$key]['value'] += $value;
    };
    foreach ($items as $item) {
      $qty = (float)($item['quantity'] ?? 0);
      $value = (float)($item['total_value'] ?? 0);
      $add($summary, 'CFOP', (string)($item['cfop'] ?? ''), $qty, $value);
      $add($summary, 'CST ICMS', (string)($item['icms_cst'] ?? ''), $qty, $value);
      $add($summary, 'CSOSN', (string)($item['icms_csosn'] ?? ''), $qty, $value);
      $add($summary, 'CST PIS', (string)($item['pis_cst'] ?? ''), $qty, $value);
      $add($summary, 'CST COFINS', (string)($item['cofins_cst'] ?? ''), $qty, $value);
    }
    $rows = array_values($summary);
    usort($rows, static fn(array $a, array $b): int => [$a['group'],$a['code']] <=> [$b['group'],$b['code']]);
    return $rows;
  }
}

if (!function_exists('nexa_inventory_book_meta')) {
  /** @return array{product_pages:int,summary_pages:int,page_count:int,final_page:int,final_sheet:int} */
  function nexa_inventory_book_meta(array $inventory, array $items): array {
    $summary = nexa_inventory_report_summary($items);
    $productPages = max(1, (int)ceil(max(1, count($items)) / 20));
    $summaryPages = max(1, (int)ceil(max(1, count($summary)) / 18));
    $pageCount = $productPages + $summaryPages;
    $initialPage = max(1, (int)($inventory['initial_page'] ?? 1));
    $initialSheet = max(1, (int)($inventory['initial_sheet'] ?? $initialPage));
    return [
      'product_pages'=>$productPages,
      'summary_pages'=>$summaryPages,
      'page_count'=>$pageCount,
      'final_page'=>$initialPage + $pageCount - 1,
      'final_sheet'=>$initialSheet + $pageCount - 1,
    ];
  }
}

if (!function_exists('nexa_inventory_book_header')) {
  function nexa_inventory_book_header(Fpdf $pdf, array $inventory, array $identity, int $pageNo, int $finalPage, int $sheetNo, int $finalSheet, string $title): void {
    $pdf->setFont('Helvetica', 'B', 10);
    $pdf->cell(190, 5, NexaFiscalPdf::enc($title), 0, 0, 'L');
    $pdf->cell(81, 5, NexaFiscalPdf::enc('Livro ' . str_pad((string)max(1,(int)($inventory['book_number'] ?? 1)), 2, '0', STR_PAD_LEFT)), 0, 1, 'R');
    $pdf->setFont('Helvetica', '', 7.2);
    $company = nexa_pdf_company_line($identity);
    $pdf->cell(190, 4, NexaFiscalPdf::enc($company), 0, 0, 'L');
    $pdf->cell(81, 4, NexaFiscalPdf::enc('Página ' . str_pad((string)$pageNo,3,'0',STR_PAD_LEFT) . ' de ' . str_pad((string)$finalPage,3,'0',STR_PAD_LEFT)), 0, 1, 'R');
    $pdf->cell(190, 4, NexaFiscalPdf::enc('Inventário levantado em ' . date('d/m/Y', strtotime((string)($inventory['inventory_date'] ?? date('Y-m-d'))))), 0, 0, 'L');
    $pdf->cell(81, 4, NexaFiscalPdf::enc('Folha ' . str_pad((string)$sheetNo,3,'0',STR_PAD_LEFT) . ' de ' . str_pad((string)$finalSheet,3,'0',STR_PAD_LEFT)), 0, 1, 'R');
    $pdf->setLineWidth(.4);
    $pdf->line(8, 23, 289, 23);
    $pdf->ln(2);
  }
}

if (!function_exists('nexa_inventory_book_footer')) {
  function nexa_inventory_book_footer(Fpdf $pdf, array $inventory, int $pageNo, int $sheetNo): void {
    $pdf->setY(-11);
    $pdf->setLineWidth(.2);
    $pdf->line(8, $pdf->getY(), 289, $pdf->getY());
    $pdf->setFont('Helvetica', '', 6.5);
    $pdf->cell(150, 4, NexaFiscalPdf::enc('Emitido em ' . date('d/m/Y H:i')), 0, 0, 'L');
    $pdf->cell(121, 4, NexaFiscalPdf::enc('Livro ' . max(1,(int)($inventory['book_number'] ?? 1)) . ' - Página ' . str_pad((string)$pageNo,3,'0',STR_PAD_LEFT) . ' - Folha ' . str_pad((string)$sheetNo,3,'0',STR_PAD_LEFT)), 0, 0, 'R');
  }
}

if (!function_exists('fiscal_pdf_inventory')) {
  function fiscal_pdf_inventory(array $inventory, array $items, array $identity): string {
    $meta = nexa_inventory_book_meta($inventory, $items);
    $initialPage = max(1, (int)($inventory['initial_page'] ?? 1));
    $initialSheet = max(1, (int)($inventory['initial_sheet'] ?? $initialPage));
    $finalPage = (int)$meta['final_page'];
    $finalSheet = (int)$meta['final_sheet'];
    $pageCount = (int)$meta['page_count'];
    $book = max(1, (int)($inventory['book_number'] ?? 1));
    $dateBr = date('d/m/Y', strtotime((string)($inventory['inventory_date'] ?? date('Y-m-d'))));
    $criterion = (string)($inventory['cost_method'] ?? '') === 'last' ? 'Último custo' : 'Custo médio';
    $summary = nexa_inventory_report_summary($items);
    $productChunks = array_chunk($items, 20); if (!$productChunks) $productChunks = [[]];
    $summaryChunks = array_chunk($summary, 18); if (!$summaryChunks) $summaryChunks = [[]];

    $pdf = new Fpdf('L', 'mm', 'A4');
    $pdf->setMargins(8, 8, 8);
    $pdf->setAutoPageBreak(false);
    $pdf->setTitle(NexaFiscalPdf::enc('Registro de inventário - Modelo 7'));
    $pdf->setAuthor(NexaFiscalPdf::enc((string)($identity['name'] ?? 'Nexa Próspero')));

    // Capa do livro - não consome a numeração contábil das folhas internas.
    $pdf->addPage('L');
    $pdf->setLineWidth(.7); $pdf->rect(15, 14, 267, 181);
    $pdf->setLineWidth(.2); $pdf->rect(17, 16, 263, 177);
    $pdf->setY(27);
    $pdf->setFont('Helvetica', 'B', 23);
    $pdf->cell(0, 11, NexaFiscalPdf::enc('REGISTRO DE INVENTÁRIO'), 0, 1, 'C');
    $pdf->setFont('Helvetica', 'B', 14);
    $pdf->cell(0, 8, NexaFiscalPdf::enc('MODELO 7 - LIVRO Nº ' . str_pad((string)$book, 2, '0', STR_PAD_LEFT)), 0, 1, 'C');
    $pdf->ln(12);
    $pdf->setFont('Helvetica', 'B', 14);
    $pdf->cell(0, 7, NexaFiscalPdf::enc((string)($identity['name'] ?? 'Empresa')), 0, 1, 'C');
    $pdf->setFont('Helvetica', '', 9);
    $companyParts = [];
    $cnpj = preg_replace('/\D+/', '', (string)($identity['cnpj'] ?? '')) ?: '';
    if ($cnpj !== '') $companyParts[] = 'CNPJ: ' . $cnpj;
    if (trim((string)($identity['ie'] ?? '')) !== '') $companyParts[] = 'Inscrição Estadual: ' . trim((string)$identity['ie']);
    $cityUf = trim(trim((string)($identity['city'] ?? '')) . '/' . trim((string)($identity['uf'] ?? '')), '/');
    if ($cityUf !== '') $companyParts[] = 'Município/UF: ' . $cityUf;
    foreach ($companyParts as $line) $pdf->cell(0, 5, NexaFiscalPdf::enc($line), 0, 1, 'C');

    $x=29; $y=91; $w=239; $h=14; $cellW=$w/3;
    $coverFields = [
      ['Data do inventário',$dateBr],
      ['Número do livro',str_pad((string)$book,2,'0',STR_PAD_LEFT)],
      ['Páginas/folhas numeradas',(string)$pageCount],
      ['Página inicial',str_pad((string)$initialPage,3,'0',STR_PAD_LEFT)],
      ['Página final',str_pad((string)$finalPage,3,'0',STR_PAD_LEFT)],
      ['Critério de valorização',$criterion],
      ['Folha inicial',str_pad((string)$initialSheet,3,'0',STR_PAD_LEFT)],
      ['Folha final',str_pad((string)$finalSheet,3,'0',STR_PAD_LEFT)],
      ['Produtos registrados',(string)count($items)],
    ];
    foreach ($coverFields as $idx=>$field) {
      $row=intdiv($idx,3); $col=$idx%3; $cx=$x+$col*$cellW; $cy=$y+$row*$h;
      $pdf->rect($cx,$cy,$cellW,$h);
      $pdf->setXY($cx,$cy+2); $pdf->setFont('Helvetica','',7); $pdf->cell($cellW,4,NexaFiscalPdf::enc($field[0]),0,1,'C');
      $pdf->setX($cx); $pdf->setFont('Helvetica','B',10); $pdf->cell($cellW,5,NexaFiscalPdf::enc($field[1]),0,1,'C');
    }
    $pdf->setXY(30,139); $pdf->setFont('Helvetica','',8.5);
    $note='Relação das mercadorias, matérias-primas, produtos intermediários, materiais de embalagem, produtos manufaturados e produtos em fabricação existentes no estabelecimento na data indicada.';
    $pdf->multiCell(237,5,NexaFiscalPdf::enc($note),0,'J');
    $pdf->line(35,180,125,180); $pdf->line(172,180,262,180);
    $pdf->setXY(35,181); $pdf->setFont('Helvetica','',8); $pdf->cell(90,4,NexaFiscalPdf::enc('Responsável legal'),0,0,'C');
    $pdf->setXY(172,181); $pdf->cell(90,4,NexaFiscalPdf::enc('Contador responsável'),0,0,'C');

    $columns = [
      ['label'=>'Código','w'=>17,'chars'=>11],
      ['label'=>'NCM/CEST','w'=>22,'chars'=>16],
      ['label'=>'Descrição da mercadoria','w'=>61,'chars'=>45],
      ['label'=>'Grupo','w'=>29,'chars'=>21],
      ['label'=>'Un.','w'=>8,'chars'=>4,'align'=>'C'],
      ['label'=>'Quantidade','w'=>19,'chars'=>12,'align'=>'R'],
      ['label'=>'Valor unit.','w'=>20,'chars'=>12,'align'=>'R'],
      ['label'=>'Valor total','w'=>22,'chars'=>13,'align'=>'R'],
      ['label'=>'CFOP','w'=>12,'chars'=>7,'align'=>'C'],
      ['label'=>'CST','w'=>11,'chars'=>6,'align'=>'C'],
      ['label'=>'CSOSN','w'=>13,'chars'=>7,'align'=>'C'],
      ['label'=>'PIS','w'=>11,'chars'=>6,'align'=>'C'],
      ['label'=>'COFINS','w'=>13,'chars'=>7,'align'=>'C'],
    ];

    $pageNo=$initialPage; $sheetNo=$initialSheet;
    foreach ($productChunks as $chunk) {
      $pdf->addPage('L');
      nexa_inventory_book_header($pdf,$inventory,$identity,$pageNo,$finalPage,$sheetNo,$finalSheet,'REGISTRO DE INVENTÁRIO - MODELO 7');
      nexa_pdf_table_header($pdf,$columns,5.5,5.5);
      if (!$chunk) {
        $pdf->setFont('Helvetica','',8); $pdf->cell(array_sum(array_column($columns,'w')),8,NexaFiscalPdf::enc('Nenhum produto encontrado para os filtros selecionados.'),1,1,'C');
      } else {
        foreach ($chunk as $item) {
          $ncmCest=trim((string)($item['ncm'] ?? ''));
          if (trim((string)($item['cest'] ?? '')) !== '') $ncmCest .= ($ncmCest!==''?'/':'') . trim((string)$item['cest']);
          nexa_pdf_table_row($pdf,$columns,[
            (string)($item['product_code'] ?? ''),$ncmCest,(string)($item['product_name'] ?? ''),(string)($item['product_group'] ?? ''),(string)($item['unit'] ?? 'UN'),
            nexa_pdf_qty($item['quantity'] ?? 0),nexa_pdf_money($item['valuation_cost'] ?? 0),nexa_pdf_money($item['total_value'] ?? 0),
            (string)($item['cfop'] ?? ''),(string)($item['icms_cst'] ?? ''),(string)($item['icms_csosn'] ?? ''),(string)($item['pis_cst'] ?? ''),(string)($item['cofins_cst'] ?? ''),
          ],5.6,5.2);
        }
      }
      nexa_inventory_book_footer($pdf,$inventory,$pageNo,$sheetNo);
      $pageNo++; $sheetNo++;
    }

    $summaryColumns = [
      ['label'=>'Grupo fiscal','w'=>62,'chars'=>38],
      ['label'=>'Código','w'=>49,'chars'=>30],
      ['label'=>'Produtos','w'=>42,'chars'=>15,'align'=>'R'],
      ['label'=>'Quantidade','w'=>55,'chars'=>20,'align'=>'R'],
      ['label'=>'Valor total','w'=>63,'chars'=>22,'align'=>'R'],
    ];
    foreach ($summaryChunks as $summaryIndex=>$chunk) {
      $pdf->addPage('L');
      nexa_inventory_book_header($pdf,$inventory,$identity,$pageNo,$finalPage,$sheetNo,$finalSheet,'REGISTRO DE INVENTÁRIO - TOTALIZAÇÕES');
      if ($summaryIndex===0) {
        $pdf->setFont('Helvetica','',7); $pdf->cell(90,5,NexaFiscalPdf::enc('Produtos'),1,0,'C'); $pdf->cell(90,5,NexaFiscalPdf::enc('Quantidade total'),1,0,'C'); $pdf->cell(91,5,NexaFiscalPdf::enc('Valor total do inventário'),1,1,'C');
        $pdf->setFont('Helvetica','B',10); $pdf->cell(90,7,NexaFiscalPdf::enc((string)count($items)),1,0,'C'); $pdf->cell(90,7,NexaFiscalPdf::enc(nexa_pdf_qty($inventory['total_quantity'] ?? 0)),1,0,'C'); $pdf->cell(91,7,NexaFiscalPdf::enc('R$ ' . nexa_pdf_money($inventory['total_value'] ?? 0)),1,1,'C');
        $pdf->ln(2);
      }
      $pdf->setFont('Helvetica','B',8); $pdf->cell(0,5,NexaFiscalPdf::enc('Totais separados por enquadramento fiscal'),0,1,'C');
      nexa_pdf_table_header($pdf,$summaryColumns,5.8,6.2);
      if (!$chunk) {
        $pdf->setFont('Helvetica','',8); $pdf->cell(271,8,NexaFiscalPdf::enc('Nenhuma totalização fiscal disponível.'),1,1,'C');
      } else {
        foreach ($chunk as $row) {
          nexa_pdf_table_row($pdf,$summaryColumns,[(string)$row['group'],(string)$row['code'],(string)(int)$row['count'],nexa_pdf_qty($row['qty']),'R$ ' . nexa_pdf_money($row['value'])],5.6,6.1);
        }
      }
      if ($summaryIndex===count($summaryChunks)-1) {
        $y=max($pdf->getY()+9,155); $pdf->setXY(20,$y); $pdf->setFont('Helvetica','B',8);
        $pdf->cell(257,5,NexaFiscalPdf::enc('Declaramos que as informações deste livro representam o inventário do estabelecimento na data indicada.'),0,1,'C');
        $pdf->line(35,181,125,181); $pdf->line(172,181,262,181);
        $pdf->setXY(35,182); $pdf->setFont('Helvetica','',7.5); $pdf->cell(90,4,NexaFiscalPdf::enc('Responsável legal'),0,0,'C');
        $pdf->setXY(172,182); $pdf->cell(90,4,NexaFiscalPdf::enc('Contador responsável'),0,0,'C');
      }
      nexa_inventory_book_footer($pdf,$inventory,$pageNo,$sheetNo);
      $pageNo++; $sheetNo++;
    }

    return (string)$pdf->output('', 'S');
  }
}

if (!function_exists('accounting_pdf_documents_report')) {
  function accounting_pdf_documents_report(array $data): string {
    $pdf = nexa_pdf_base($data, 'Relatório de documentos fiscais - Central do Contador', 'L');
    $pdf->seriesLine .= ' - Movimento: ' . (string)($data['movement_label'] ?? 'Todos (geral)');
    $pdf->filterLine = trim((string)($data['filter_line'] ?? ''));
    $pdf->addPage('L');
    $columns = [
      ['label'=>'Data','w'=>17,'chars'=>10,'align'=>'C'],
      ['label'=>'Movimento','w'=>21,'chars'=>14,'align'=>'C'],
      ['label'=>'Tipo','w'=>11,'chars'=>7,'align'=>'C'],
      ['label'=>'Número','w'=>15,'chars'=>11,'align'=>'R'],
      ['label'=>'Série','w'=>8,'chars'=>6,'align'=>'C'],
      ['label'=>'Participante','w'=>39,'chars'=>28],
      ['label'=>'CPF/CNPJ','w'=>22,'chars'=>16],
      ['label'=>'Natureza da operação','w'=>35,'chars'=>25],
      ['label'=>'Situação','w'=>21,'chars'=>15,'align'=>'C'],
      ['label'=>'Chave de acesso','w'=>56,'chars'=>44],
      ['label'=>'Total','w'=>22,'chars'=>13,'align'=>'R'],
    ];
    nexa_pdf_table_header($pdf,$columns,5.2,5.7);
    foreach ((array)($data['documents'] ?? []) as $doc) {
      nexa_pdf_need_page($pdf,4.9,$columns,'L',5.2,5.7);
      $date=(string)($doc['issue_datetime'] ?? $doc['created_at'] ?? '');
      $isReturn = !empty($doc['_is_devolution']);
      $direction = strtoupper((string)($doc['direction'] ?? ''));
      $movement = $isReturn ? ($direction==='ENTRADA'?'Dev. entrada':'Dev. saída') : ($direction==='ENTRADA'?'Entrada':'Saída');
      nexa_pdf_table_row($pdf,$columns,[
        $date!==''?date('d/m/Y',strtotime($date)):'',$movement,nexa_pdf_doc_label((string)($doc['model'] ?? '')),(string)($doc['number'] ?? ''),(string)($doc['series'] ?? ''),
        (string)($doc['recipient_name'] ?? 'CONSUMIDOR FINAL'),(string)($doc['recipient_document'] ?? ''),(string)($doc['operation_nature'] ?? ''),(string)($doc['status'] ?? ''),(string)($doc['access_key'] ?? ''),nexa_pdf_money($doc['total_document'] ?? 0),
      ],4.7,4.9);
    }
    $tot=(array)($data['totals'] ?? []);
    $pdf->ln(2); $pdf->setFont('Helvetica','B',7.5);
    $pdf->cell(0,5,NexaFiscalPdf::enc('Documentos: ' . count((array)($data['documents'] ?? [])) . ' | Total fiscal válido: R$ ' . nexa_pdf_money($tot['total_document'] ?? 0) . ' | ICMS: R$ ' . nexa_pdf_money($tot['total_icms'] ?? 0) . ' | PIS: R$ ' . nexa_pdf_money($tot['total_pis'] ?? 0) . ' | COFINS: R$ ' . nexa_pdf_money($tot['total_cofins'] ?? 0)),0,1,'R');
    return (string)$pdf->output('', 'S');
  }
}
