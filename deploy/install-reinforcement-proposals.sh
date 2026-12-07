#!/usr/bin/env bash
# Instala as PROPOSTAS DE REFORÇO: o reforço de crédito passa a exigir uma proposta aprovada.
# Só acrescenta três colunas a cis_credit_proposals (tipo, contrato_ref, prestacao_ref); não altera Contractos, Extracto nem Caixa.
set -euo pipefail
cd "$(dirname "$0")/.."
umask 077
[[ -f deploy/.env ]] || { echo 'BLOQUEADO: deploy/.env ausente.' >&2; exit 1; }
sudo -v
APP=(sudo -n docker compose --env-file deploy/.env -f deploy/mysql-only.yaml -f deploy/compose.preview.yaml)
mig=backend/database/migrations/2026_12_07_100001_cis_credit_proposals_reforco.php
echo '=== CIS | INSTALAR PROPOSTAS DE REFORÇO ==='
"${APP[@]}" build api-preview
code_sha="$(sha256sum "$mig" | cut -d' ' -f1)"
image_sha="$("${APP[@]}" run --rm --no-deps --entrypoint sha256sum api-preview /srv/cis/${mig#backend/} | cut -d' ' -f1)"
[[ "$code_sha" == "$image_sha" ]] || { echo 'BLOQUEADO: imagem da API desactualizada. Faça git pull.' >&2; exit 1; }
"${APP[@]}" run --rm --no-deps api-preview php artisan migrate --path="${mig#backend/}" --force
echo 'Instalado. A partir de agora o reforço de crédito só se regista a partir de uma proposta de reforço aprovada.'
echo 'Criar: Propostas › Nova proposta › Reforço de crédito (ou no contrato › Alterações de crédito › Reforço).'
