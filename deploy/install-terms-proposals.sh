#!/usr/bin/env bash
# Instala as PROPOSTAS DE ALTERAÇÃO DE TERMOS (reestruturação do saldo de um contrato).
# Só acrescenta a coluna termos a cis_credit_proposals; não altera Contractos, Extracto nem Caixa.
set -euo pipefail
cd "$(dirname "$0")/.."
umask 077
[[ -f deploy/.env ]] || { echo 'BLOQUEADO: deploy/.env ausente.' >&2; exit 1; }
sudo -v
APP=(sudo -n docker compose --env-file deploy/.env -f deploy/mysql-only.yaml -f deploy/compose.preview.yaml)
mig0=backend/database/migrations/2026_12_07_100001_cis_credit_proposals_reforco.php
mig=backend/database/migrations/2026_12_28_100001_cis_credit_proposals_termos.php
echo '=== CIS | INSTALAR PROPOSTAS DE ALTERAÇÃO DE TERMOS ==='
"${APP[@]}" build api-preview
code_sha="$(sha256sum "$mig" | cut -d' ' -f1)"
image_sha="$("${APP[@]}" run --rm --no-deps --entrypoint sha256sum api-preview /srv/cis/${mig#backend/} | cut -d' ' -f1)"
[[ "$code_sha" == "$image_sha" ]] || { echo 'BLOQUEADO: imagem da API desactualizada. Faça git pull.' >&2; exit 1; }
"${APP[@]}" run --rm --no-deps api-preview php artisan migrate --path="${mig0#backend/}" --path="${mig#backend/}" --force
echo "Instalado. As propostas passam a ter o tipo «Alteração de termos»."
echo "Aplicar: contrato › Pagamentos › Alterações de crédito › Alteração de termos."
