#!/usr/bin/env bash
#
# Publicador de plugins · GitHub — lanzador para macOS (doble clic).
#
# Usa el PHP portatil que viene en la carpeta php/; si no esta, usa el
# del sistema (brew install php).
#
# Si macOS lo bloquea por venir de internet, haz clic derecho sobre el
# archivo y elige "Abrir", o ejecuta una vez desde Terminal:
#     xattr -d com.apple.quarantine publicador.command
#
set -euo pipefail

DIR="$(cd "$(dirname "$0")" && pwd)"

if [[ ! -x "$DIR/publicador" ]]; then
	echo "No se encuentra el lanzador publicador junto a este archivo." >&2
	echo "Descomprime el ZIP entero antes de usarlo." >&2
	exit 1
fi

exec "$DIR/publicador" "$@"
