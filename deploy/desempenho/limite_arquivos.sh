#!/bin/bash
# Nexa Próspero - limite de tamanho dos arquivos enviados pelo painel.
#
# O PHP do Ubuntu vem com limite de 2 MB por arquivo (upload_max_filesize) e 8 MB
# por envio (post_max_size). O WhatsApp e o Chat interno do Nexa aceitam até 64 MB,
# então o servidor precisa aceitar 70 MB por arquivo e 80 MB por envio.
#
# Vale para TODAS as versões do PHP instaladas e para os dois jeitos de rodar o PHP
# (PHP-FPM e módulo do Apache), porque o servidor pode ter mais de uma versão e o site
# pode estar usando uma diferente da mais nova. SÓ AUMENTA: limite maior é mantido.
# No fim, confere pelo próprio site (página temporária, apagada na hora) o limite em uso.
#
# Uso (como root): bash /var/www/nexa/deploy/desempenho/limite_arquivos.sh
set -uo pipefail
ALVO_UP=70
ALVO_POST=80
NOME="99-nexa-limite-arquivos.ini"

[ "$(id -u)" -eq 0 ] || { echo "ERRO: rode como root."; exit 1; }

to_mb() { # 2M -> 2, 1G -> 1024, 8388608 -> 8, vazio -> 0
  local v="${1^^}"; local n="${v//[!0-9]/}"; [ -z "$n" ] && n=0
  case "$v" in *G) echo $(( n * 1024 ));; *M) echo "$n";; *K) echo $(( n / 1024 ));; *) echo $(( n / 1048576 ));; esac
}

# Valor em uso numa configuração do PHP (versão + tipo fpm/apache2).
valor_atual() { # $1 versão, $2 sapi, $3 chave
  local v="$1" sapi="$2" k="$3" bin="/usr/bin/php$1"
  if [ "$sapi" = "fpm" ] && command -v "php-fpm$v" >/dev/null 2>&1; then
    "php-fpm$v" -i 2>/dev/null | awk -F'=>' -v k="$k" '$1 ~ "^"k" " {gsub(/ /,"",$2); print $2; exit}'
  elif [ -x "$bin" ]; then
    PHP_INI_SCAN_DIR="/etc/php/$v/$sapi/conf.d" "$bin" -c "/etc/php/$v/$sapi/php.ini" -r "echo ini_get('$k');" 2>/dev/null
  fi
}

mexeu=0
for dir in /etc/php/*/fpm/conf.d /etc/php/*/apache2/conf.d; do
  [ -d "$dir" ] || continue
  v="$(echo "$dir" | cut -d/ -f4)"; sapi="$(echo "$dir" | cut -d/ -f5)"
  up="$(to_mb "$(valor_atual "$v" "$sapi" upload_max_filesize)")"
  post="$(to_mb "$(valor_atual "$v" "$sapi" post_max_size)")"
  novo_up=$(( up > ALVO_UP ? up : ALVO_UP )); novo_post=$(( post > ALVO_POST ? post : ALVO_POST ))
  [ "$novo_post" -le "$novo_up" ] && novo_post=$(( novo_up + 10 ))
  if [ "$novo_up" -eq "$up" ] && [ "$novo_post" -eq "$post" ]; then
    echo "PHP $v ($sapi): já aceita ${up} MB por arquivo e ${post} MB por envio."
    continue
  fi
  printf '; Nexa Próspero - limite dos arquivos enviados pelo painel (deploy/desempenho/limite_arquivos.sh)\nupload_max_filesize = %sM\npost_max_size = %sM\n' "$novo_up" "$novo_post" > "$dir/$NOME"
  echo "PHP $v ($sapi): de ${up} MB para ${novo_up} MB por arquivo (envio até ${novo_post} MB)."
  mexeu=1
done

# Pool do PHP-FPM ou site do Apache com o limite fixado ("php_admin_value") vencem o conf.d: ajusta também.
for f in /etc/php/*/fpm/pool.d/*.conf /etc/apache2/sites-enabled/*.conf; do
  [ -f "$f" ] || continue
  if grep -Eq '^\s*(php_admin_value|php_value)[[:space:]\[]+(upload_max_filesize|post_max_size)' "$f"; then
    cp -a "$f" "$f.bak-nexa-$(date +%Y%m%d%H%M%S)"
    sed -i -E \
      -e "s/^(\s*php_(admin_)?value\[upload_max_filesize\]\s*=\s*).*/\1${ALVO_UP}M/" \
      -e "s/^(\s*php_(admin_)?value\[post_max_size\]\s*=\s*).*/\1${ALVO_POST}M/" \
      -e "s/^(\s*php_(admin_)?value\s+upload_max_filesize\s+).*/\1${ALVO_UP}M/" \
      -e "s/^(\s*php_(admin_)?value\s+post_max_size\s+).*/\1${ALVO_POST}M/" "$f"
    echo "Ajustado também: $f (cópia de segurança .bak-nexa-*)."
    mexeu=1
  fi
done

# .user.ini na pasta do sistema também pode fixar o limite.
for d in /var/www/nexa /var/www/nexa-homolog; do
  [ -f "$d/.user.ini" ] && grep -Eq 'upload_max_filesize|post_max_size' "$d/.user.ini" && echo "ATENÇÃO: $d/.user.ini também define o limite; confira esse arquivo."
done

# Recarrega o que estiver rodando (sem tirar o sistema do ar).
for svc in $(systemctl list-units --type=service --state=running --no-legend 'php*-fpm.service' 2>/dev/null | awk '{print $1}'); do
  v="${svc#php}"; v="${v%-fpm.service}"
  if "php-fpm$v" -t >/dev/null 2>&1; then systemctl reload "$svc" && echo "Recarregado: $svc"; else echo "ERRO: configuração do $svc inválida; confira $NOME."; fi
done
if systemctl is-active --quiet apache2; then
  if apache2ctl -t >/dev/null 2>&1; then systemctl reload apache2 && echo "Recarregado: apache2"; else echo "ERRO: configuração do Apache inválida; nada recarregado."; fi
fi

# Conferência pelo próprio site: página temporária com nome aleatório, apagada logo em seguida.
TMPN="limite-$(head -c 12 /dev/urandom | od -An -tx1 | tr -d ' \n').php"
for d in /var/www/nexa /var/www/nexa-homolog; do
  [ -d "$d" ] || continue
  printf '<?php echo ini_get("upload_max_filesize"), " / ", ini_get("post_max_size"), " (PHP ", PHP_VERSION, " ", PHP_SAPI, ")";\n' > "$d/$TMPN"
  chmod 644 "$d/$TMPN"
  host="app.nexaprospero.com.br"; [ "$d" = "/var/www/nexa-homolog" ] && host="homolog.nexaprospero.com.br"
  sleep 1
  res="$(curl -s -m 10 -H "Host: $host" "http://127.0.0.1/$TMPN" 2>/dev/null | head -c 200)"
  rm -f "$d/$TMPN"
  echo "Em uso agora em $host: ${res:-não foi possível conferir}"
done
[ "$mexeu" -eq 1 ] && echo "Pronto: limites aumentados." || echo "Nada precisou mudar."
