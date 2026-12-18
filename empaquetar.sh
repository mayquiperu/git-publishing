#!/usr/bin/env bash
#
# Empaqueta el Publicador para Windows, macOS y Linux.
#
# Descarga el PHP portatil de cada plataforma (una sola vez: se cachea en
# .php-cache/) y arma un ZIP por sistema operativo dentro de dist/.
#
# Uso:
#   ./empaquetar.sh                 arma los cuatro paquetes
#   ./empaquetar.sh windows         solo Windows x64
#   ./empaquetar.sh macos-arm64     solo macOS Apple Silicon
#   ./empaquetar.sh macos-x64       solo macOS Intel
#   ./empaquetar.sh linux           solo Linux x64
#   ./empaquetar.sh --limpiar       borra dist/ y .php-cache/
#
set -euo pipefail

DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DIST="$DIR/dist"
CACHE="$DIR/.php-cache"
STAGE="$DIST/.stage"

# PHP oficial de Windows: NTS y compilado con VS2022 (vs16), el runtime
# que ya traen la mayoria de los PC. Trae curl y openssl como DLL aparte.
WIN_URL="https://downloads.php.net/~windows/releases/archives/php-8.3.26-nts-Win32-vs16-x64.zip"

# PHP estatico de static-php-cli: binario unico, sin dependencias de
# sistema, con curl y openssl ya dentro.
SPC_BASE="https://dl.static-php.dev/static-php-cli/common"
SPC_VER="8.5.8"

usage() {
	sed -n '3,15p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
}

# ---------------------------------------------------------------- utilidades

need() { # <url> <destino>
	local url="$1" dest="$2"
	[[ -f "$dest" ]] && return 0
	echo "   Descargando $(basename "$dest") ..."
	curl -fsSL --retry 3 -o "$dest.part" "$url"
	mv "$dest.part" "$dest"
}

to_crlf() { # <archivo>  Windows necesita fin de linea CRLF en los .bat
	local f="$1"
	[[ -f "$f" ]] || return 0
	sed -i 's/\r$//; s/$/\r/' "$f"
}

stage() { # <destino>  copia los archivos de la aplicacion
	local out="$1"
	rm -rf "$out"
	mkdir -p "$out/php"
	cp "$DIR/index.php" "$DIR/README.md" "$DIR/LEEME.txt" \
	   "$DIR/publicador" "$DIR/Publicador.bat" "$DIR/Publicador.command" "$out/"
	cp -r "$DIR/img" "$out/img"
	chmod +x "$out/publicador" "$out/Publicador.command"
}

zipit() { # <nombre de carpeta>
	local name="$1"
	(cd "$STAGE" && rm -f "$DIST/$name.zip" && zip -qr "$DIST/$name.zip" "$name")
	echo "   -> dist/$name.zip  ($(du -h "$DIST/$name.zip" | cut -f1))"
}

# ------------------------------------------------------------------ paquetes

build_windows() {
	local name="publicador-windows-x64"
	local out="$STAGE/$name"
	echo "- Windows x64"
	stage "$out"
	need "$WIN_URL" "$CACHE/php-win.zip"
	unzip -qo "$CACHE/php-win.zip" -d "$out/php"
	# Sin esto PHP arranca pero no puede cargar curl: todo pediria red.
	cat > "$out/php/php.ini" <<'INI'
; Configuracion minima del Publicador de plugins.
extension_dir = "ext"
extension = curl
extension = openssl
extension = fileinfo
date.timezone = UTC
INI
	# Archivos que no hace falta distribuir.
	rm -rf "$out/php/dev" "$out/php/php-cgi.exe" "$out/php/php-win.exe" "$out/php/deplister.exe"
	to_crlf "$out/Publicador.bat"
	zipit "$name"
}

build_macos() { # <arquitectura: aarch64 | x86_64>
	local arch="$1"
	local name="publicador-macos-$arch"
	local out="$STAGE/$name"
	echo "- macOS $arch"
	stage "$out"
	need "$SPC_BASE/php-$SPC_VER-cli-macos-$arch.tar.gz" "$CACHE/php-macos-$arch.tar.gz"
	tar -xzf "$CACHE/php-macos-$arch.tar.gz" -C "$out/php"
	chmod +x "$out/php/php"
	zipit "$name"
}

build_linux() {
	local name="publicador-linux-x64"
	local out="$STAGE/$name"
	echo "- Linux x64"
	stage "$out"
	need "$SPC_BASE/php-$SPC_VER-cli-linux-x86_64.tar.gz" "$CACHE/php-linux-x86_64.tar.gz"
	tar -xzf "$CACHE/php-linux-x86_64.tar.gz" -C "$out/php"
	chmod +x "$out/php/php"
	zipit "$name"
}

# --------------------------------------------------------------------- main

if [[ "${1:-}" == "--limpiar" ]]; then
	rm -rf "$DIST" "$CACHE"
	echo "Borrados dist/ y .php-cache/."
	exit 0
fi

for tool in curl zip unzip tar; do
	command -v "$tool" >/dev/null 2>&1 || { echo "Falta $tool: sudo apt install $tool" >&2; exit 1; }
done

php -l "$DIR/index.php" >/dev/null || { echo "index.php tiene errores de sintaxis." >&2; exit 1; }
bash -n "$DIR/publicador" || { echo "publicador tiene errores de sintaxis." >&2; exit 1; }

mkdir -p "$DIST" "$CACHE" "$STAGE"

target="${1:-todo}"
case "$target" in
	windows)     build_windows ;;
	macos-arm64) build_macos aarch64 ;;
	macos-x64)   build_macos x86_64 ;;
	linux)       build_linux ;;
	todo)
		build_windows
		build_macos aarch64
		build_macos x86_64
		build_linux
		;;
	*) usage; exit 2 ;;
esac

rm -rf "$STAGE"
echo
echo "Listo. ZIPs en $DIST"
ls -lh "$DIST"/*.zip 2>/dev/null || true
