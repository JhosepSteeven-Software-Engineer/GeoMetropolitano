#!/usr/bin/env bash
#
# publicar_devioz.sh — publica este proyecto en el monorepo de la empresa.
#
# Uso:
#   tools/publicar_devioz.sh [ruta-al-clon-de-Proyectos] [--no-push]
#
# Por defecto usa $HOME/ProyectosDevioz. Solo publica archivos commiteados
# (git archive HEAD), de modo que credenciales, dumps crudos y backups
# ignorados por .gitignore nunca salen del equipo.
#
set -euo pipefail

SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DEST="${1:-$HOME/ProyectosDevioz}"
FOLDER="Huamani_Jhosep-GeoMetropolitano"
REPO_URL="https://github.com/DeviozCompany/Proyectos.git"
PUSH=1

if [[ "${2:-}" == "--no-push" ]]; then
    PUSH=0
fi

# 1. El repo de desarrollo debe estar limpio: se publica lo commiteado.
if [[ -n "$(git -C "$SRC" status --porcelain)" ]]; then
    echo "ERROR: hay cambios sin commitear en $SRC" >&2
    echo "       commitea (o descarta) antes de publicar." >&2
    exit 1
fi

# 2. Clonar el monorepo si no existe.
if [[ ! -d "$DEST/.git" ]]; then
    echo "Clonando $REPO_URL en $DEST ..."
    mkdir -p "$(dirname "$DEST")"
    git clone "$REPO_URL" "$DEST"
fi

if ! git -C "$DEST" remote get-url origin | grep -q 'DeviozCompany/Proyectos'; then
    echo "ERROR: $DEST no es un clon de DeviozCompany/Proyectos" >&2
    exit 1
fi

# 3. Actualizar el monorepo.
echo "Actualizando $DEST ..."
git -C "$DEST" pull --ff-only origin main

# 4. Exportar solo lo commiteado y reemplazar la carpeta del proyecto.
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
git -C "$SRC" archive --format=tar HEAD | tar -x -C "$TMP"

DEST_DIR="$DEST/$FOLDER"
rm -rf "$DEST_DIR"
mkdir -p "$DEST_DIR"
cp -a "$TMP/." "$DEST_DIR/"

# 5. Commit y push si hay cambios.
cd "$DEST"
if [[ -z "$(git status --porcelain -- "$FOLDER")" ]]; then
    echo "Sin cambios que publicar: $FOLDER ya está al día."
    exit 0
fi

git add -A -- "$FOLDER"
git commit -m "feat: actualiza $FOLDER" \
    -m "Sincronizado desde el repositorio de desarrollo (git archive HEAD)."

if [[ "$PUSH" -eq 1 ]]; then
    git push origin main
    echo "Publicado: https://github.com/DeviozCompany/Proyectos/tree/main/$FOLDER"
else
    echo "Commit local creado en $DEST (sin push por --no-push)."
fi
