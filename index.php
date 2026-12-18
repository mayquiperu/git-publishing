<?php
/**
 * Publicador local de plugins en GitHub Releases.
 * Uso personal en localhost. No subir esta carpeta a producción.
 */
declare(strict_types=1);

/**
 * Dónde guardar el token y el log.
 *
 * 1. Si el config de XAMPP (/opt/lampp/var/github-publisher) se puede leer y
 *    escribir desde este proceso, se sigue usando: es donde guarda la versión
 *    servida por Apache y así no se mueve de sitio.
 * 2. Fuera de XAMPP (app de escritorio, CLI): ~/.config/github-publisher.
 * 3. Último recurso: el directorio clásico, si es escribible.
 */
function default_config_dir(): string {
	$legacy       = '/opt/lampp/var/github-publisher';
	$legacyConfig = $legacy . '/config.json';

	if (is_readable($legacyConfig) && is_writable($legacyConfig)) {
		return $legacy;
	}

	$home    = getenv('HOME');
	$xdg     = getenv('XDG_CONFIG_HOME');
	$userDir = '';
	if (is_string($xdg) && '' !== $xdg) {
		$userDir = rtrim($xdg, '/') . '/github-publisher';
	} elseif (is_string($home) && '' !== $home && '/' !== $home) {
		$userDir = rtrim($home, '/') . '/.config/github-publisher';
	} else {
		// Windows: no existe la variable HOME. Usamos %APPDATA% y, si falta,
		// %USERPROFILE%, que siempre está definida en cualquier sesión.
		$base = getenv('APPDATA');
		if (!is_string($base) || '' === $base) {
			$base = getenv('USERPROFILE');
		}
		if (is_string($base) && '' !== $base) {
			$userDir = rtrim($base, "\\/") . DIRECTORY_SEPARATOR . 'github-publisher';
		}
	}
	if ('' !== $userDir) {
		return $userDir;
	}

	return (is_dir($legacy) && is_writable($legacy)) ? $legacy : sys_get_temp_dir() . '/github-publisher';
}

$configDir  = getenv('GITHUB_PUBLISHER_CONFIG_DIR') ?: default_config_dir();
$configFile = $configDir . '/config.json';
$logFile    = $configDir . '/log.txt';

function load_config(string $file): array {
	if (!is_file($file)) {
		return array();
	}
	$data = json_decode((string) file_get_contents($file), true);
	return is_array($data) ? $data : array();
}

function save_config(string $dir, string $file, array $data): bool {
	if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
		return false;
	}
	if (!is_writable($dir)) {
		return false;
	}
	$written = file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
	if (false === $written) {
		return false;
	}
	chmod($file, 0600);
	return true;
}

function log_line(string $text): void {
	global $configDir, $logFile;
	if (!is_dir($configDir)) {
		@mkdir($configDir, 0700, true);
	}
	@file_put_contents(
		$logFile,
		'[' . gmdate('Y-m-d H:i:s') . '] ' . $text . PHP_EOL,
		FILE_APPEND
	);
}

function esc($value): string {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/**
 * Llamada a la API de GitHub.
 * $jsonBody: cuerpo JSON (crear release, crear repo).
 * $rawBody:  cuerpo binario (subir el ZIP).
 */
function github_request(string $method, string $url, string $token, ?array $jsonBody = null, ?string $rawBody = null): array {
	$headers = array(
		'Authorization: Bearer ' . $token,
		'Accept: application/vnd.github+json',
		'User-Agent: Local-GitHub-Publisher/2.0',
		'X-GitHub-Api-Version: 2022-11-28',
	);

	$ch = curl_init($url);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($ch, CURLOPT_HEADER, true);
	curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
	curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 20);
	curl_setopt($ch, CURLOPT_TIMEOUT, 180);

	if (null !== $jsonBody) {
		$headers[] = 'Content-Type: application/json';
		// Sin "Expect: 100-continue": el 100 intermedio rompe el parseo de cabeceras.
		$headers[] = 'Expect:';
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($jsonBody, JSON_UNESCAPED_SLASHES));
	} elseif (null !== $rawBody) {
		$headers[] = 'Content-Type: application/zip';
		// Sin "Expect: 100-continue": GitHub lo rechaza con HTTP 408 en subidas grandes.
		$headers[] = 'Expect:';
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
	} else {
		$headers[] = 'Expect:';
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
	}

	$raw        = curl_exec($ch);
	$status     = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	// Tamaño real de las cabeceras (incluye los bloques intermedios, p. ej. 100 Continue).
	$headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
	$error      = curl_error($ch);
	curl_close($ch);

	if (false === $raw) {
		log_line('ERROR de red en ' . $method . ' ' . $url . ' :: ' . $error);
		return array('status' => 0, 'data' => null, 'raw' => '', 'error' => $error ?: 'No se pudo conectar con GitHub.', 'scopes' => '');
	}

	// Con CURLOPT_HEADER la respuesta trae cabeceras + cuerpo: separamos.
	$raw    = (string) $raw;
	$body   = $raw;
	$head   = '';
	$scopes = '';
	if ($headerSize > 0 && $headerSize <= strlen($raw)) {
		$head = substr($raw, 0, $headerSize);
		$body = substr($raw, $headerSize);
	} else {
		$split = explode("\r\n\r\n", $raw, 2);
		if (2 === count($split)) {
			$head = $split[0];
			$body = $split[1];
		}
	}
	foreach (preg_split('/\r\n|\n/', $head) as $line) {
		if (stripos($line, 'x-oauth-scopes:') === 0) {
			$scopes = trim(substr($line, strlen('x-oauth-scopes:')));
		}
	}

	$data = json_decode($body, true);
	log_line($method . ' ' . $url . ' -> HTTP ' . $status . ($scopes ? ' (scopes: ' . $scopes . ')' : ''));

	return array('status' => $status, 'data' => $data, 'raw' => $body, 'error' => '', 'scopes' => $scopes);
}

function api_error(array $response, string $fallback): string {
	if (!empty($response['error'])) {
		return $response['error'];
	}
	if (!empty($response['data']['message'])) {
		$message = (string) $response['data']['message'];
		if (!empty($response['data']['errors'][0]['message'])) {
			$message .= ' — ' . $response['data']['errors'][0]['message'];
		}
		return $message;
	}
	$raw = trim((string) ($response['raw'] ?? ''));
	if ('' !== $raw && strlen($raw) < 400) {
		return $fallback . ': ' . $raw;
	}
	return $fallback . ' (HTTP ' . (int) $response['status'] . ')';
}

/**
 * Crea un repositorio con un commit inicial (necesario para poder crear releases).
 */
function create_repository(string $owner, string $repo, string $description, bool $public, string $token): array {
	$me = github_request('GET', 'https://api.github.com/user', $token);
	if (200 !== $me['status']) {
		return $me;
	}

	$login = isset($me['data']['login']) ? (string) $me['data']['login'] : '';
	if ('' !== $login && 0 === strcasecmp($login, $owner)) {
		$url = 'https://api.github.com/user/repos';
	} else {
		$url = 'https://api.github.com/orgs/' . rawurlencode($owner) . '/repos';
	}

	return github_request(
		'POST',
		$url,
		$token,
		array(
			'name'        => $repo,
			'description' => $description,
			'private'     => !$public,
			'auto_init'   => true,
		)
	);
}

/**
 * Lista las releases de un repositorio con sus archivos.
 */
function list_releases(string $owner, string $repo, string $token): array {
	$response = github_request('GET', 'https://api.github.com/repos/' . $owner . '/' . $repo . '/releases?per_page=20', $token);
	if (200 !== $response['status']) {
		return array('error' => api_error($response, 'No se pudieron listar las releases'), 'releases' => array());
	}
	$releases = array();
	foreach ((array) ($response['data'] ?? array()) as $release) {
		$assets = array();
		foreach ((array) ($release['assets'] ?? array()) as $asset) {
			$assets[] = array(
				'name' => (string) ($asset['name'] ?? ''),
				'size' => (int) ($asset['size'] ?? 0),
				'url'  => (string) ($asset['browser_download_url'] ?? ''),
				'id'   => (int) ($asset['id'] ?? 0),
			);
		}
		$releases[] = array(
			'id'         => (int) ($release['id'] ?? 0),
			'tag'        => (string) ($release['tag_name'] ?? ''),
			'name'       => (string) ($release['name'] ?? ''),
			'url'        => (string) ($release['html_url'] ?? ''),
			'draft'      => !empty($release['draft']),
			'prerelease' => !empty($release['prerelease']),
			'body'       => (string) ($release['body'] ?? ''),
			'assets'     => $assets,
		);
	}
	return array('error' => '', 'releases' => $releases);
}

/**
 * Assets ya publicados en una release.
 */
function release_assets(int $release_id, string $owner, string $repo, string $token): array {
	$response = github_request('GET', 'https://api.github.com/repos/' . $owner . '/' . $repo . '/releases/' . $release_id . '/assets', $token);
	if (200 !== $response['status']) {
		return array();
	}
	$assets = array();
	foreach ((array) ($response['data'] ?? array()) as $asset) {
		$assets[] = array(
			'id'   => (int) ($asset['id'] ?? 0),
			'name' => (string) ($asset['name'] ?? ''),
		);
	}
	return $assets;
}

/**
 * Resuelve el nombre real del repositorio en GitHub.
 * GitHub convierte los espacios en guiones: "centro de búsqueda" -> "centro-de-búsqueda".
 * Devuelve [ruta_api, nombre_real] o [null, null] si no existe.
 */
function resolve_repo(string $owner, string $repo, string $token): array {
	$candidates = array( $repo );
	$normalized = str_replace( ' ', '-', $repo );
	if ( $normalized !== $repo ) {
		$candidates[] = $normalized;
	}
	$hyphenless = str_replace( '-', ' ', $repo );
	if ( ! in_array( $hyphenless, $candidates, true ) ) {
		$candidates[] = $hyphenless;
	}

	foreach ( $candidates as $candidate ) {
		$path = rawurlencode( $owner ) . '/' . rawurlencode( $candidate );
		$info = github_request('GET', 'https://api.github.com/repos/' . $path, $token);
		if ( 200 === $info['status'] ) {
			return array( $path, $candidate, $info );
		}
	}
	return array( null, null, null );
}

/**
 * Repositorios de la cuenta autenticada (para saber el nombre exacto).
 */
function list_user_repos(string $token): array {
	$response = github_request('GET', 'https://api.github.com/user/repos?per_page=100&sort=updated', $token);
	if (200 !== $response['status']) {
		return array('error' => api_error($response, 'No se pudieron listar tus repositorios'), 'repos' => array());
	}
	$repos = array();
	foreach ((array) ($response['data'] ?? array()) as $repo) {
		$repos[] = array(
			'name'     => (string) ($repo['name'] ?? ''),
			'full'     => (string) ($repo['full_name'] ?? ''),
			'private'  => !empty($repo['private']),
			'url'      => (string) ($repo['html_url'] ?? ''),
			'has_gh'   => !empty($repo['has_issues']) || !empty($repo['has_wiki']),
			'pushed'   => (string) ($repo['pushed_at'] ?? ''),
			'releases' => (int) ($repo['releases_url'] ?? 0),
		);
	}
	return array('error' => '', 'repos' => $repos);
}

/**
 * Añade parámetros a una URL (equivalente a add_query_arg, sin WordPress).
 */
/**
 * Llamada a la API con reintentos: GitHub cierra la conexión cuando detecta
 * demasiadas peticiones seguidas («secondary rate limit»).
 */
function github_request_retry(string $method, string $url, string $token, ?array $jsonBody = null, int $intentos = 4): array {
	$respuesta = array();
	for ($i = 1; $i <= $intentos; $i++) {
		$respuesta   = github_request($method, $url, $token, $jsonBody);
		$status      = (int) $respuesta['status'];
		$message     = (string) ($respuesta['data']['message'] ?? '');
		// Respuesta que no se puede interpretar (sin JSON): típico del corte del
		// «secondary rate limit» de GitHub, que devuelve 400/403 o cierra la conexión.
		$sinDatos    = null === $respuesta['data'] || '' === $message;
		$reintentar = 0 === $status
			|| in_array($status, array(408, 429, 500, 502, 503, 504), true)
			|| ((400 === $status || 403 === $status) && $sinDatos)
			|| (403 === $status && false !== stripos($message, 'rate limit'));
		if (!$reintentar || $i === $intentos) {
			return $respuesta;
		}
		$espera = 3 * $i;
		log_line('Reintento ' . $i . '/' . ($intentos - 1) . ' en ' . $method . ' ' . $url . ' (HTTP ' . $status . ', espera ' . $espera . 's)');
		sleep($espera);
	}
	return $respuesta;
}

/**
 * Pone el nombre del asset en el formato que GitHub admite: solo letras,
 * números, guiones, puntos y guiones bajos, terminado en .zip.
 *
 * Los acentos se pasan a ASCII (á→a, ñ→n), los espacios y símbolos se
 * convierten en guion y, si falta la extensión, se le pone .zip.
 * Así no hace falta renombrar el archivo a mano.
 */
function normalize_asset_name(string $name): string {
	$name = trim(basename($name));

	// Quitar la extensión .zip (con cualquier mayúsculas) para reconstruirla.
	$base = (string) preg_replace('/\.zip$/i', '', $name);

	// Transliterar acentos y caracteres ajenos al alfabeto.
	if (function_exists('iconv')) {
		$translit = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $base);
		if (is_string($translit) && '' !== $translit) {
			$base = $translit;
		}
	}
	$base = strtr(
		$base,
		array(
			'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'ã' => 'a', 'å' => 'a',
			'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
			'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
			'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o', 'õ' => 'o',
			'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
			'ñ' => 'n', 'ç' => 'c', 'ß' => 'ss',
			'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N', 'Ç' => 'C',
		)
	);

	// Todo lo que no esté permitido pasa a guion; los guiones seguidos se juntan.
	$base = (string) preg_replace('/[^A-Za-z0-9_.-]+/', '-', $base);
	$base = (string) preg_replace('/-+/', '-', $base);
	$base = trim($base, '-.');

	if ('' === $base) {
		$base = 'plugin';
	}

	return $base . '.zip';
}

/**
 * Ruta (relativa al repo) de la imagen del logo dentro de assets/img.
 *
 * Prefiere la que lleva "logo" en el nombre y la que empieza por el nombre del
 * repositorio (orderhub-logo.png, checkouthub-logo.png…). Descarta los logos
 * blancos o en negativo, que no se ven sobre el fondo blanco de GitHub.
 * Devuelve '' si no hay ninguna candidata.
 */
function find_logo_path(array $files, string $slug): string {
	$best      = '';
	$bestScore = -1;
	$slug      = strtolower(trim($slug));

	foreach (array_keys($files) as $path) {
		if (!preg_match('#^assets/img/[^/]+\.(png|svg|jpe?g|webp)$#i', $path)) {
			continue;
		}
		$base = strtolower(basename($path));
		if (preg_match('/blanco|white|negativo|negative/', $base)) {
			continue;
		}
		$score = 0;
		if ('' !== $slug && 0 === strpos($base, $slug)) {
			$score += 8; // orderhub-logo.png para el repo "orderhub"
		} elseif ('' !== $slug && false !== strpos($base, $slug)) {
			$score += 4;
		}
		if (false !== strpos($base, 'logo')) {
			$score += 2;
		}
		if ($score > $bestScore) {
			$bestScore = $score;
			$best      = $path;
		}
	}

	return $bestScore >= 2 ? $best : '';
}

/**
 * Añade el logo al README.md que viaja en el ZIP (y que por tanto se sube al
 * repositorio). Si el plugin no trae README.md, se crea uno con el nombre y la
 * descripción de su cabecera. Devuelve la ruta del logo usada ('' = sin cambios).
 */
function add_logo_to_readme(array &$files, string $slug): string {
	$logo = find_logo_path($files, $slug);
	if ('' === $logo) {
		return '';
	}

	// Nombre visible y descripción del plugin (cabecera del archivo principal).
	$name = '';
	$desc = '';
	foreach ($files as $path => $content) {
		if (!preg_match('#^[^/]+\.php$#', $path)) {
			continue;
		}
		if ('' === $name && preg_match('/^[ \t\/*#@]*Plugin Name:\s*(.+)$/mi', $content, $m)) {
			$name = trim($m[1]);
		}
		if ('' === $desc && preg_match('/^[ \t\/*#@]*Description:\s*(.+)$/mi', $content, $m)) {
			$desc = trim($m[1]);
		}
		if ('' !== $name && '' !== $desc) {
			break;
		}
	}
	$alt = trim(str_replace(array('[', ']', '|'), '', '' !== $name ? $name : $slug));
	if ('' === $alt) {
		$alt = 'Logo';
	}

	if (isset($files['README.md'])) {
		if (false !== strpos($files['README.md'], $logo)) {
			return ''; // Ya lo lleva: nada que tocar.
		}
		$files['README.md'] = '![' . $alt . '](' . $logo . ')' . "\n\n" . $files['README.md'];
		return $logo;
	}

	// No hay README.md: se crea con el logo y la descripción del plugin.
	$body = '# ' . $alt . "\n\n![" . $alt . '](' . $logo . ')' . "\n\n";
	if ('' !== $desc) {
		$body .= $desc . "\n";
	}
	$files['README.md'] = $body;
	return $logo;
}

/**
 * Sube el contenido de un ZIP a la rama del repositorio en un solo commit y,
 * si la etiqueta de la release ya existe, la mueve al commit nuevo para que el
 * «Source code (zip)» que genera GitHub lleve el código del plugin.
 *
 * Solo añade o actualiza archivos: no borra ninguno (el ZIP no siempre lleva
 * todo lo que hay en el repo, p. ej. .github/workflows).
 *
 * @return array{ok:bool, steps:array, error:string}
 */
function sync_zip_to_repo(string $repoPath, string $branch, string $zipBinary, string $tag, string $assetName, string $token, bool $addLogo = true): array {
	$steps = array();

	if ('' === $zipBinary) {
		return array('ok' => false, 'steps' => $steps, 'error' => 'No se pudo leer el ZIP para subir el código.');
	}

	$tmp = tempnam(sys_get_temp_dir(), 'ghpub');
	if (false === $tmp || false === file_put_contents($tmp, $zipBinary)) {
		return array('ok' => false, 'steps' => $steps, 'error' => 'No se pudo preparar un archivo temporal con el ZIP.');
	}

	$za = new ZipArchive();
	if (true !== $za->open($tmp)) {
		@unlink($tmp);
		return array('ok' => false, 'steps' => $steps, 'error' => 'El ZIP no se pudo abrir (¿está corrupto?).');
	}

	$files = array();
	for ($i = 0; $i < $za->numFiles; $i++) {
		$name = (string) $za->getNameIndex($i);
		if ('' === $name || '/' === substr($name, -1)) {
			continue; // Carpeta.
		}
		$name = ltrim($name, '/');
		if (false !== strpos($name, '..') || 0 === strpos($name, '.git/') || '.git' === $name || false !== strpos($name, '/.git/') || false !== strpos($name, '/.github/') || false !== strpos($name, 'node_modules/')) {
			continue;
		}
		$base = basename($name);
		if ('.DS_Store' === $base || preg_match('/\.(zip|log)$/i', $base)) {
			continue;
		}
		$content = $za->getFromIndex($i);
		if (false === $content) {
			continue;
		}
		$files[$name] = $content;
	}
	$za->close();
	@unlink($tmp);

	if (!$files) {
		return array('ok' => false, 'steps' => $steps, 'error' => 'El ZIP no contiene ningún archivo que subir.');
	}

	// Si todo vive en una sola carpeta (searchhub/...), se sube su contenido a la raíz.
	$top         = array();
	$hasRootFile = false;
	foreach (array_keys($files) as $path) {
		$parts         = explode('/', $path, 2);
		$top[$parts[0]] = true;
		if (!isset($parts[1])) {
			$hasRootFile = true;
		}
	}
	if (1 === count($top) && !$hasRootFile) {
		$prefix  = array_keys($top)[0] . '/';
		$stripped = array();
		foreach ($files as $path => $content) {
			$stripped[substr($path, strlen($prefix))] = $content;
		}
		$files  = $stripped;
		$steps[] = 'ZIP con carpeta <code>' . esc($prefix) . '</code>: se sube su contenido en la raíz del repositorio.';
	}

	// Logo en el README: así todo lo que subas ya lo lleva en su página de GitHub.
	$repoName = false !== strrchr($repoPath, '/') ? substr(strrchr($repoPath, '/'), 1) : $repoPath;
	if ($addLogo) {
		$logoUsed = add_logo_to_readme($files, $repoName);
		if ('' !== $logoUsed) {
			$steps[] = 'Logo añadido al <code>README.md</code> (<code>' . esc($logoUsed) . '</code>).';
		}
	}

	// 1. Rama y commit actuales (la base del árbol).
	$ref = github_request_retry('GET', 'https://api.github.com/repos/' . $repoPath . '/git/ref/heads/' . rawurlencode($branch), $token);
	if (200 !== $ref['status'] || empty($ref['data']['object']['sha'])) {
		return array('ok' => false, 'steps' => $steps, 'error' => 'No se pudo leer la rama <code>' . esc($branch) . '</code>. ' . esc(api_error($ref, 'Error al leer la rama')));
	}
	$headSha = (string) $ref['data']['object']['sha'];

	$head = github_request_retry('GET', 'https://api.github.com/repos/' . $repoPath . '/git/commits/' . $headSha, $token);
	if (200 !== $head['status'] || empty($head['data']['tree']['sha'])) {
		return array('ok' => false, 'steps' => $steps, 'error' => 'No se pudo leer el último commit. ' . esc(api_error($head, 'Error al leer el commit')));
	}
	$baseTree = (string) $head['data']['tree']['sha'];

	// 2. El contenido de los textos va inline en el árbol (una sola petición);
	//    solo los binarios necesitan su blob aparte. Así no disparamos una
	//    ráfaga de POST que GitHub termina cortando.
	$tree     = array();
	$expected = array(); // path => sha esperada del blob.
	$binaries = 0;
	foreach ($files as $path => $content) {
		$isText = '' !== $content && false === strpos($content, "\0") && (!function_exists('mb_check_encoding') || mb_check_encoding($content, 'UTF-8'));
		if ($isText) {
			$tree[]                = array('path' => $path, 'mode' => '100644', 'type' => 'blob', 'content' => $content);
			$expected[$path]       = sha1('blob ' . strlen($content) . "\0" . $content); // SHA de git: blob <tamaño>\0<contenido>
			continue;
		}
		$blob = github_request_retry('POST', 'https://api.github.com/repos/' . $repoPath . '/git/blobs', $token, array('content' => base64_encode($content), 'encoding' => 'base64'));
		if (201 !== $blob['status'] || empty($blob['data']['sha'])) {
			return array('ok' => false, 'steps' => $steps, 'error' => 'Falló al preparar el archivo <code>' . esc($path) . '</code>. ' . esc(api_error($blob, 'Error al crear el archivo')));
		}
		$tree[]              = array('path' => $path, 'mode' => '100644', 'type' => 'blob', 'sha' => (string) $blob['data']['sha']);
		$expected[$path]     = (string) $blob['data']['sha'];
		$binaries++;
	}
	if ($binaries > 0) {
		$steps[] = $binaries . ' archivo(s) binario(s) preparados aparte; el resto va en el propio commit.';
	}

	// 3. Si el árbol actual ya tiene exactamente estos archivos, no se repite commit.
	$sameTree = false;
	$current  = github_request_retry('GET', 'https://api.github.com/repos/' . $repoPath . '/git/trees/' . $baseTree . '?recursive=1', $token);
	if (200 === $current['status'] && !empty($current['data']['tree'])) {
		$existing = array();
		foreach ((array) $current['data']['tree'] as $item) {
			if ('blob' === ($item['type'] ?? '') && !empty($item['path']) && !empty($item['sha'])) {
				$existing[(string) $item['path']] = (string) $item['sha'];
			}
		}
		$sameTree = true;
		foreach ($expected as $path => $sha) {
			if (!isset($existing[$path]) || $existing[$path] !== $sha) {
				$sameTree = false;
				break;
			}
		}
	}

	if ($sameTree) {
		$commitSha = $headSha;
		$steps[]   = 'El repositorio ya tiene exactamente estos ' . count($tree) . ' archivo(s): no hace falta un commit nuevo.';
	} else {
		$newTree = github_request_retry('POST', 'https://api.github.com/repos/' . $repoPath . '/git/trees', $token, array('base_tree' => $baseTree, 'tree' => $tree));
		if (201 !== $newTree['status'] || empty($newTree['data']['sha'])) {
			return array('ok' => false, 'steps' => $steps, 'error' => 'No se pudo crear el árbol. ' . esc(api_error($newTree, 'Error al crear el árbol')));
		}

		$newCommit = github_request_retry(
			'POST',
			'https://api.github.com/repos/' . $repoPath . '/git/commits',
			$token,
			array(
				'message' => 'Contenido de ' . $assetName . ' (' . $tag . ')',
				'tree'    => (string) $newTree['data']['sha'],
				'parents' => array($headSha),
			)
		);
		if (201 !== $newCommit['status'] || empty($newCommit['data']['sha'])) {
			return array('ok' => false, 'steps' => $steps, 'error' => 'No se pudo crear el commit. ' . esc(api_error($newCommit, 'Error al crear el commit')));
		}
		$commitSha = (string) $newCommit['data']['sha'];

		// 4. Actualizar la rama.
		$upd = github_request_retry('PATCH', 'https://api.github.com/repos/' . $repoPath . '/git/refs/heads/' . rawurlencode($branch), $token, array('sha' => $commitSha, 'force' => false));
		if (200 !== $upd['status']) {
			return array(
				'ok'    => false,
				'steps' => $steps,
				'error' => 'No se pudo actualizar la rama <code>' . esc($branch) . '</code>. ' . esc(api_error($upd, 'Error al actualizar la rama')) . ' Si alguien más subió cambios, ejecuta <code>git pull --rebase</code> y vuelve a publicar.',
			);
		}
		$steps[] = 'Código subido al repositorio: commit <code>' . esc(substr($commitSha, 0, 7)) . '</code> en <code>' . esc($branch) . '</code> con ' . count($tree) . ' archivo(s).';
	}

	// 5. La etiqueta de la release, apuntando al commit con el código.
	//    Ojo: el update va en /git/refs/ (plural) con la referencia completa.
	if ('' !== $tag) {
		$tagRef = github_request_retry('GET', 'https://api.github.com/repos/' . $repoPath . '/git/ref/tags/' . rawurlencode($tag), $token);
		if (200 === $tagRef['status'] && !empty($tagRef['data']['object']['sha'])) {
			$tagType = (string) ($tagRef['data']['object']['type'] ?? 'commit');
			$tagSha  = (string) $tagRef['data']['object']['sha'];
			if ('commit' === $tagType && $tagSha === $commitSha) {
				$steps[] = 'La etiqueta <code>' . esc($tag) . '</code> ya apuntaba al commit con el código.';
			} else {
				$move = github_request_retry('PATCH', 'https://api.github.com/repos/' . $repoPath . '/git/refs/tags/' . rawurlencode($tag), $token, array('sha' => $commitSha, 'force' => true));
				if (200 === $move['status']) {
					$steps[] = 'Etiqueta <code>' . esc($tag) . '</code> movida al commit con el código: el «Source code (zip)» de GitHub ya incluye el plugin.';
				} else {
					$steps[] = '<strong style="color:#b23;">La etiqueta <code>' . esc($tag) . '</code> no se pudo mover: ' . esc(api_error($move, 'Error al mover la etiqueta')) . '</strong>';
				}
			}
		} else {
			$steps[] = 'No existe la etiqueta <code>' . esc($tag) . '</code> todavía; se creará al publicar la release.';
		}
	}

	return array('ok' => true, 'steps' => $steps, 'error' => '');
}

function url_with(string $base, array $args): string {
	$sep = strpos($base, '?') === false ? '?' : '&';
	return $base . $sep . http_build_query($args);
}

$config = load_config($configFile);

// Releases en JSON. Lo pide el navegador al elegir otro repositorio, para
// actualizar el desplegable sin recargar la página entera.
if ('releases' === (string) ($_GET['json'] ?? '')) {
	header('Content-Type: application/json; charset=utf-8');
	$tokenJson = (string) ($config['token'] ?? '');
	$ownerJson = trim((string) ($_GET['owner'] ?? ''));
	$repoJson  = trim((string) ($_GET['repo'] ?? ''));
	$outJson   = array('error' => '', 'releases' => array());
	if ('' === $tokenJson) {
		$outJson['error'] = 'No hay token guardado.';
	} elseif ('' === $ownerJson || '' === $repoJson) {
		$outJson['error'] = 'Falta el repositorio.';
	} else {
		$resolvedJson = resolve_repo($ownerJson, $repoJson, $tokenJson);
		$outJson      = list_releases($ownerJson, null !== $resolvedJson[1] ? $resolvedJson[1] : $repoJson, $tokenJson);
	}
	echo json_encode($outJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	exit;
}

$result = null;
$error  = '';
$steps  = array();

$values = array(
	'owner'      => $config['owner'] ?? 'mayquiperu',
	'repo'       => $config['repo'] ?? 'orderhub',
	'tag'        => $config['tag'] ?? '',
	'name'       => $config['name'] ?? '',
	'asset_name' => $config['asset_name'] ?? '',
	'notes'      => $config['notes'] ?? '',
);

// ?sel=owner/repo — llega al hacer clic en un repositorio de la lista.
// Va antes del bloque POST: el formulario se envía a la misma URL (con su
// ?sel=) y los datos del POST mandan sobre esto, así que no estorba.
$selRepo = trim((string) ($_GET['sel'] ?? ''));
if ('' !== $selRepo) {
	$selParts = explode('/', $selRepo, 2);
	if (2 === count($selParts) && '' !== $selParts[0] && '' !== $selParts[1]) {
		$selChanged = ($selParts[0] !== $values['owner'] || $selParts[1] !== $values['repo']);
		$values['owner'] = $selParts[0];
		$values['repo']  = $selParts[1];
		if ($selChanged) {
			// Lo recordado era de otro repositorio: no arrastramos versión,
			// título, notas ni nombre del asset.
			$values['tag']        = '';
			$values['name']       = '';
			$values['notes']      = '';
			$values['asset_name'] = '';
		}
		$config['owner'] = $values['owner'];
		$config['repo']  = $values['repo'];
		save_config($configDir, $configFile, $config);
	}
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	$action = $_POST['action'] ?? '';

	if ('forget' === $action) {
		unset($config['token']);
		save_config($configDir, $configFile, $config);
		header('Location: ' . strtok((string) $_SERVER['REQUEST_URI'], '?'));
		exit;
	}

	// Comprobar el token: muestra con qué cuenta y qué permisos se entra.
	if ('check_token' === $action) {
		$token = trim((string) ($_POST['token'] ?? ''));
		if ('' === $token) {
			$token = (string) ($config['token'] ?? '');
		}
		if ('' === $token) {
			$error = 'No hay token: pégalo y guarda.';
		} else {
			$me = github_request('GET', 'https://api.github.com/user', $token);
			if (200 !== $me['status']) {
				$error = 'El token no es válido. ' . api_error($me, 'No se pudo leer tu usuario de GitHub');
			} else {
				$steps[] = 'Token válido. Cuenta: <strong>' . esc($me['data']['login'] ?? '?') . '</strong>';
				$steps[] = 'Permisos del token: <code>' . esc('' !== $me['scopes'] ? $me['scopes'] : 'no informados') . '</code>';
				if (false === strpos((string) $me['scopes'], 'repo')) {
					$steps[] = '<strong style="color:#b23;">Falta el permiso <code>repo</code>: sin él no se pueden crear repositorios ni releases.</strong>';
				}
			}
		}
	}

	// Crear un repositorio nuevo desde la aplicación.
	if ('create_repo' === $action) {
		$owner = trim((string) ($_POST['owner'] ?? ''));
		$repo  = trim((string) ($_POST['repo'] ?? ''));
		$token = trim((string) ($_POST['token'] ?? ''));
		if ('' === $token) {
			$token = (string) ($config['token'] ?? '');
		}
		$description = trim((string) ($_POST['description'] ?? ''));
		$public      = !empty($_POST['repo_public']);

		if (!$token || !$owner || !$repo) {
			$error = 'Para crear el repositorio completa token, propietario y nombre del repositorio.';
		} else {
			$exists = resolve_repo($owner, $repo, $token);
			if (null !== $exists[0]) {
				$error = 'El repositorio <strong>' . esc($owner . '/' . $repo) . '</strong> ya existe. Puedes crear la release directamente.';
			} else {
				$created = create_repository($owner, $repo, $description, $public, $token);
				if (201 !== $created['status']) {
					$error = 'No se pudo crear el repositorio. ' . api_error($created, 'Error al crear el repositorio');
				} else {
					$steps[] = 'Repositorio creado: <a href="' . esc($created['data']['html_url'] ?? '#') . '" target="_blank" rel="noopener">' . esc($owner . '/' . $repo) . '</a>';
					$config['owner'] = $owner;
					$config['repo']  = $repo;
					if (!empty($_POST['remember_token'])) {
						$config['token'] = $token;
					}
					save_config($configDir, $configFile, $config);
					$values['owner'] = $owner;
					$values['repo']  = $repo;
				}
			}
		}
	}

	// Borrar un repositorio completo (necesita el permiso delete_repo).
	if ('delete_repo' === $action) {
		$owner = trim((string) ($_POST['owner'] ?? ''));
		$repo  = trim((string) ($_POST['repo'] ?? ''));
		$token = trim((string) ($_POST['token'] ?? ''));
		if ('' === $token) {
			$token = (string) ($config['token'] ?? '');
		}
		if (!$token || !$owner || !$repo) {
			$error = 'Completa token, propietario y repositorio.';
		} else {
			$resolved = resolve_repo($owner, $repo, $token);
			$realName = null !== $resolved[1] ? $resolved[1] : $repo;
			$deleted  = github_request('DELETE', 'https://api.github.com/repos/' . rawurlencode($owner) . '/' . rawurlencode($realName), $token);

			if (204 === $deleted['status']) {
				$steps[] = 'Repositorio borrado: <code>' . esc($owner . '/' . $realName) . '</code>.';
				if (isset($config['repo']) && $config['repo'] === $repo) {
					$config['repo'] = '';
					save_config($configDir, $configFile, $config);
				}
			} elseif (403 === $deleted['status']) {
				$error = 'El token no tiene el permiso <code>delete_repo</code>. Regenera el token con ese permiso añadido, o borra el repositorio desde GitHub en el navegador.';
			} else {
				$error = 'No se pudo borrar el repositorio. ' . api_error($deleted, 'Error al borrar');
			}
		}
	}

	// Borrar un asset de una release.
	if ('delete_asset' === $action) {
		$owner = trim((string) ($_POST['owner'] ?? ''));
		$repo  = trim((string) ($_POST['repo'] ?? ''));
		$tag   = trim((string) ($_POST['tag'] ?? ''));
		$asset = trim((string) ($_POST['asset'] ?? ''));
		$token = trim((string) ($_POST['token'] ?? ''));
		if ('' === $token) {
			$token = (string) ($config['token'] ?? '');
		}
		if (!$token || !$owner || !$repo || !$tag || !$asset) {
			$error = 'Completa token, repositorio, etiqueta y archivo a borrar.';
		} else {
			$resolved = resolve_repo($owner, $repo, $token);
			$repoPath = null !== $resolved[0] ? $resolved[0] : ( rawurlencode($owner) . '/' . rawurlencode($repo) );
			$release  = github_request('GET', 'https://api.github.com/repos/' . $repoPath . '/releases/tags/' . rawurlencode($tag), $token);
			if (200 !== $release['status'] || empty($release['data']['id'])) {
				$error = 'No se encontró la release ' . esc($tag) . '.';
			} else {
				$deleted = false;
				foreach (release_assets((int) $release['data']['id'], $owner, $repo, $token) as $item) {
					if ($item['name'] === $asset) {
						$res = github_request('DELETE', 'https://api.github.com/repos/' . $repoPath . '/releases/assets/' . (int) $item['id'], $token);
						if (204 === $res['status']) {
							$deleted = true;
						}
					}
				}
				if ($deleted) {
					$steps[] = 'Archivo borrado: <code>' . esc($asset) . '</code> de la release ' . esc($tag) . '.';
				} else {
					$error = 'No se pudo borrar <code>' . esc($asset) . '</code>.';
				}
			}
		}
	}

	// Guardar el token sin necesidad de crear una release.
	if ('save_token' === $action) {
		$newToken = trim((string) ($_POST['token'] ?? ''));
		if ('' !== $newToken) {
			$config['token'] = $newToken;
		}
		if (empty($config['token'])) {
			$error = 'Pega el token que quieres guardar.';
		} else {
			$config['owner'] = trim((string) ($_POST['owner'] ?? $config['owner'] ?? 'mayquiperu'));
			$config['repo']  = trim((string) ($_POST['repo'] ?? $config['repo'] ?? 'orderhub'));
			if (!save_config($configDir, $configFile, $config)) {
				$error = 'No se pudo guardar el token en ' . $configFile . '. Revisa los permisos de esa carpeta.';
			} else {
				header('Location: ' . strtok((string) $_SERVER['REQUEST_URI'], '?') . '?saved=token');
				exit;
			}
		}
	}

	if ('publish' === $action) {
		$values['owner']      = trim((string) ($_POST['owner'] ?? ''));
		$values['repo']       = trim((string) ($_POST['repo'] ?? ''));
		$values['tag']        = trim((string) ($_POST['tag'] ?? ''));
		$values['name']       = trim((string) ($_POST['name'] ?? ''));
		$values['asset_name'] = trim((string) ($_POST['asset_name'] ?? ''));
		$values['notes']      = trim((string) ($_POST['notes'] ?? ''));

		$typedToken = trim((string) ($_POST['token'] ?? ''));
		$token      = '' !== $typedToken ? $typedToken : (string) ($config['token'] ?? '');

		if ('' !== $values['tag'] && 'v' !== $values['tag'][0]) {
			$values['tag'] = 'v' . $values['tag'];
		}

		if (!$token || !$values['owner'] || !$values['repo'] || !$values['tag']) {
			$error = 'Completa token, propietario, repositorio y versión.';
		} elseif (empty($_FILES['zip']) || UPLOAD_ERR_OK !== $_FILES['zip']['error'] || !is_uploaded_file($_FILES['zip']['tmp_name'])) {
			$error = 'Selecciona un archivo ZIP válido.';
		} else {
			$originalName = basename((string) $_FILES['zip']['name']);
			if (!preg_match('/\.zip$/i', $originalName)) {
				$error = 'El archivo subido debe ser un ZIP: <code>' . esc($originalName) . '</code> no termina en <code>.zip</code>.';
			} else {
				$typedName    = '' !== $values['asset_name'] ? $values['asset_name'] : $originalName;
				$assetName    = normalize_asset_name($typedName);
				$assetRenamed = ($assetName !== $typedName);
				$values['asset_name'] = $assetName;
				$resolved = resolve_repo($values['owner'], $values['repo'], $token);
				$repoPath = null !== $resolved[0] ? $resolved[0] : ( rawurlencode($values['owner']) . '/' . rawurlencode($values['repo']) );
				$repoInfo = null !== $resolved[2] ? $resolved[2] : array('status' => 404, 'data' => null, 'raw' => '', 'error' => '', 'scopes' => '');

				if (200 !== $repoInfo['status']) {
					$error = 'No pude acceder al repositorio ' . esc($values['owner'] . '/' . $values['repo']) . '. Si todavía no existe, usa el botón <strong>Crear repositorio</strong>. También revisa el token y que sea público para el actualizador. ' . api_error($repoInfo, 'Repositorio no disponible');
				} else {
					$steps[] = 'Repositorio accesible: <code>' . esc($values['owner'] . '/' . $values['repo']) . '</code>';
					if (null !== $resolved[1] && $resolved[1] !== $values['repo']) {
						$steps[] = 'GitHub guarda este repositorio como <code>' . esc($resolved[1]) . '</code> (convierte los espacios en guiones).';
					}
					$steps[] = 'Permisos del token: <code>' . esc('' !== $repoInfo['scopes'] ? $repoInfo['scopes'] : 'no informados') . '</code>';
					if (isset($repoInfo['data']['size']) && 0 === (int) $repoInfo['data']['size']) {
						$steps[] = '<strong style="color:#b23;">El repositorio está vacío: sin commits no se puede crear una release. Añade un archivo (por ejemplo un README) en GitHub y vuelve a intentarlo.</strong>';
					}

					// Rama por defecto real del repositorio (puede ser main o master)
					// y comprobación de que tenga commits.
					$default_branch = isset($repoInfo['data']['default_branch']) && $repoInfo['data']['default_branch'] ? (string) $repoInfo['data']['default_branch'] : 'main';
					$steps[]        = 'Rama por defecto del repositorio: <code>' . esc($default_branch) . '</code>';

					$releaseName = '' !== $values['name'] ? $values['name'] : $values['repo'] . ' ' . $values['tag'];
					$releaseBody = array(
						'tag_name'   => $values['tag'],
						'name'       => $releaseName,
						'body'       => $values['notes'],
						'draft'      => false,
						'prerelease' => false,
					);

					// Si se eligió una release existente en el selector, la localizamos
					// directamente y nos saltamos el intento de creación.
					$release     = null;
					$existingTag = trim((string) ($_POST['existing_tag'] ?? ''));
					if ('' !== $existingTag && $existingTag === $values['tag']) {
						$found = github_request('GET', 'https://api.github.com/repos/' . $repoPath . '/releases/tags/' . rawurlencode($values['tag']), $token);
						if (200 === $found['status'] && !empty($found['data']['id'])) {
							$release = $found;
							$steps[] = 'Release existente <code>' . esc($values['tag']) . '</code> localizada: el ZIP se subirá a ella.';
						}
					}

					if (null === $release) {
						$release = github_request(
							'POST',
							'https://api.github.com/repos/' . $repoPath . '/releases',
							$token,
							array_merge($releaseBody, array('target_commitish' => $default_branch))
						);

						// Si falla por la rama, reintentamos sin target_commitish.
						if (422 === $release['status']) {
							$release = github_request(
								'POST',
								'https://api.github.com/repos/' . $repoPath . '/releases',
								$token,
								$releaseBody
							);
						}

						if (422 === $release['status']) {
							$release = github_request('GET', 'https://api.github.com/repos/' . $repoPath . '/releases/tags/' . rawurlencode($values['tag']), $token);
							if (200 === $release['status']) {
								$steps[] = 'La release <code>' . esc($values['tag']) . '</code> ya existía; se reutiliza.';
							}
						}
					}

					if (!in_array($release['status'], array(200, 201), true) || empty($release['data']['id'])) {
						$error = 'No se pudo crear ni recuperar la release. ' . api_error($release, 'Error al crear la release');
					} else {
						$release_id = (int) $release['data']['id'];
						$steps[]    = 'Release lista: <a href="' . esc($release['data']['html_url'] ?? '#') . '" target="_blank" rel="noopener">' . esc($values['tag']) . '</a> (ID ' . $release_id . ')';

						// Release reutilizada (HTTP 200, no creada ahora): si el formulario
						// trae título o notas, se sincronizan para que no queden desfasadas.
						if (200 === (int) $release['status'] && ('' !== $values['name'] || '' !== $values['notes'])) {
							$patchBody = array();
							if ('' !== $values['name']) {
								$patchBody['name'] = $releaseName;
							}
							if ('' !== $values['notes']) {
								$patchBody['body'] = $values['notes'];
							}
							$patched = github_request('PATCH', 'https://api.github.com/repos/' . $repoPath . '/releases/' . $release_id, $token, $patchBody);
							if (200 === $patched['status']) {
								$steps[] = 'Título y notas de la release actualizados para coincidir con el formulario.';
							} else {
								$steps[] = 'No se pudieron actualizar título/notas (HTTP ' . (int) $patched['status'] . '); el resto continúa.';
							}
						}

						// Si ya existe un asset con ese nombre, lo reemplazamos.
						$replace = !empty($_POST['replace_asset']);
						foreach (release_assets($release_id, $values['owner'], $values['repo'], $token) as $asset) {
							if ($asset['name'] === $assetName && $replace) {
								$deleted = github_request(
									'DELETE',
									'https://api.github.com/repos/' . $repoPath . '/releases/assets/' . (int) $asset['id'],
									$token
								);
								if (204 !== $deleted['status']) {
									$steps[] = 'No se pudo borrar el asset anterior (HTTP ' . (int) $deleted['status'] . ').';
								}
								$steps[] = 'Se borró el asset anterior <code>' . esc($assetName) . '</code> para subirlo de nuevo.';
							} elseif ($asset['name'] === $assetName) {
								$steps[] = '<strong style="color:#b23;">Ya existe un asset llamado <code>' . esc($assetName) . '</code></strong>. Marca «Reemplazar el ZIP» para sobrescribirlo.';
							}
						}

						$zip  = file_get_contents($_FILES['zip']['tmp_name']);
						$size = (int) @filesize($_FILES['zip']['tmp_name']);
						if (!empty($assetRenamed)) {
							$steps[] = 'Nombre del asset ajustado a lo que admite GitHub: <code>' . esc($assetName) . '</code> (subido como <code>' . esc($typedName) . '</code>).';
						}
						$steps[] = 'ZIP listo: ' . esc(basename($_FILES['zip']['name'])) . ' (' . esc(number_format($size / 1024)) . ' KB)';

						$upload = github_request(
							'POST',
							'https://uploads.github.com/repos/' . $repoPath . '/releases/' . $release_id . '/assets?name=' . rawurlencode($assetName),
							$token,
							null,
							false === $zip ? '' : $zip
						);

						// Reintentos: los 408 de uploads.github.com son transitorios.
						$intentos = 0;
						while ( in_array( $upload['status'], array( 408, 502, 503, 504 ), true ) && $intentos < 3 ) {
							$intentos++;
							$steps[] = 'Reintento de subida (HTTP ' . (int) $upload['status'] . '), intento ' . $intentos . ' de 3…';
							sleep( 3 * $intentos );
							$upload = github_request(
								'POST',
								'https://uploads.github.com/repos/' . $repoPath . '/releases/' . $release_id . '/assets?name=' . rawurlencode($assetName),
								$token,
								null,
								false === $zip ? '' : $zip
							);
						}

						if (201 !== $upload['status']) {
							$steps[] = '<strong style="color:#b23;">Subida del asset: HTTP ' . (int) $upload['status'] . '</strong>';
							$error  = 'La release se creó, pero el ZIP no se pudo subir (HTTP ' . (int) $upload['status'] . '). ' . api_error($upload, 'Error al subir el asset');
							$result = array('release_url' => $release['data']['html_url'] ?? '', 'asset_url' => '', 'steps' => $steps);
						} else {
							$steps[] = 'Asset subido: <a href="' . esc($upload['data']['browser_download_url'] ?? '#') . '" target="_blank" rel="noopener">' . esc($assetName) . '</a>';

							// Subir también el código del ZIP al repositorio (opcional).
							if (!empty($_POST['sync_code'])) {
								$sync = sync_zip_to_repo($repoPath, $default_branch, false === $zip ? '' : $zip, $values['tag'], $assetName, $token, !empty($_POST['add_logo']));
								foreach ($sync['steps'] as $syncStep) {
									$steps[] = $syncStep;
								}
								if (!$sync['ok']) {
									$error = 'La release y el ZIP están bien, pero el código no se pudo subir al repositorio: ' . $sync['error'];
								}
							}

							$result  = array(
								'release_url' => $release['data']['html_url'] ?? '',
								'asset_url'   => $upload['data']['browser_download_url'] ?? '',
								'steps'       => $steps,
							);

							$config['owner']      = $values['owner'];
							$config['repo']       = $values['repo'];
							$config['asset_name'] = $assetName;
							$config['tag']        = $values['tag'];
							$config['name']       = $values['name'];
							$config['notes']      = $values['notes'];
							if (!empty($_POST['remember_token'])) {
								$config['token'] = $token;
							}
							save_config($configDir, $configFile, $config);
						}
					}
				}
			}
		}
	}
}

// Repositorios de la cuenta. Se cargan solos cuando hay token, para poder
// mostrarlos arriba del formulario y elegirlos con un clic.
$my_repos = array();
$token    = (string) ($config['token'] ?? '');
if ('' !== $token) {
	$my_repos = list_user_repos($token);
} elseif (isset($_GET['mine']) && '1' === $_GET['mine']) {
	$error = 'Necesitas un token guardado para ver tus repositorios.';
}

// Listado de releases (GET).
$listing = array();
if (isset($_GET['list']) && '1' === $_GET['list']) {
	$token = (string) ($config['token'] ?? '');
	$owner = trim((string) ($_GET['owner'] ?? $values['owner']));
	$repo  = trim((string) ($_GET['repo'] ?? $values['repo']));
	if ('' === $token) {
		$error = 'Necesitas un token guardado para listar releases.';
	} else {
		$resolved_list = resolve_repo($owner, $repo, $token);
		$listing = list_releases($owner, null !== $resolved_list[1] ? $resolved_list[1] : $repo, $token);
	}
}

// Releases existentes para el selector del formulario. Se cargan solas cuando
// hay token; si algo falla se avisa debajo del desplegable sin bloquear el envío.
$selector = array('error' => '', 'releases' => array());
$tokenSel = (string) ($config['token'] ?? '');
if ('' !== $tokenSel && '' !== (string) $values['owner'] && '' !== (string) $values['repo']) {
	$resolvedSel  = resolve_repo((string) $values['owner'], (string) $values['repo'], $tokenSel);
	$selector = list_releases((string) $values['owner'], null !== $resolvedSel[1] ? $resolvedSel[1] : (string) $values['repo'], $tokenSel);
}
?>
<!doctype html>
<html lang="es">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>Publicador de plugins · GitHub</title>
	<style>
		:root{--navy:#14315c;--navy2:#0e2444;--orange:#f4761f;--orange2:#dd6412;--bg:#f4f6f9;--border:#e3e8ef;--muted:#6b7280;--text:#1f2937}
		*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text);font:15px/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif}
		.wrap{max-width:860px;margin:28px auto;padding:0 16px}.hero{background:#fff;color:var(--text);border:1px solid var(--border);border-radius:14px;padding:24px 28px 34px;margin-bottom:18px;box-shadow:0 8px 24px rgba(11,39,68,.10);position:relative}
		.hero-top{display:flex;align-items:center;justify-content:space-between;gap:16px}
		.hero-logo{height:96px;width:auto;display:block}
		.hero-by{position:absolute;right:28px;bottom:12px;font-size:13px;font-weight:700;color:#F0621A;white-space:nowrap;letter-spacing:.2px}
		.hero-by a{color:#F0621A;text-decoration:none}
		.hero-by a:hover{text-decoration:underline}
		.hero p{margin:12px 0 0;color:var(--muted)}.card{background:#fff;border:1px solid var(--border);border-radius:12px;padding:22px 24px;margin-bottom:16px}
		label{display:block;font-weight:700;color:var(--navy);font-size:13px;margin:0 0 6px}input[type=text],input[type=password],textarea,select{width:100%;padding:10px 12px;border:1px solid #cfd6e0;border-radius:7px;font:inherit;background:#fff}input:focus,textarea:focus,select:focus{outline:2px solid rgba(244,118,31,.3);border-color:var(--orange)}
		.release-line{display:flex;gap:10px;align-items:center}.release-line select{flex:1;min-width:0}.release-line .btn{margin-right:0;white-space:nowrap}
		.chips{display:flex;flex-wrap:wrap;gap:10px}.chip{display:flex;flex-direction:column;gap:2px;padding:10px 14px;border:1px solid #cfd6e0;border-radius:9px;background:#fff;text-decoration:none;color:var(--text);min-width:180px;transition:border-color .12s,background .12s}.chip:hover{border-color:var(--orange);background:#fff8f2}.chip strong{color:var(--navy);font-size:14px;word-break:break-all}.chip span{color:var(--muted);font-size:12px}.chip-on{border-color:var(--orange);background:#fff2e6;box-shadow:0 0 0 2px rgba(244,118,31,.25)}
		.grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}.field{margin-bottom:14px}.hint{color:var(--muted);font-size:12px;margin-top:5px}.btn{display:inline-flex;align-items:center;justify-content:center;border:0;border-radius:8px;padding:11px 20px;background:var(--orange);color:#fff;font-weight:700;cursor:pointer;text-decoration:none;margin-right:8px}.btn:hover{background:var(--orange2)}.btn-secondary{background:var(--navy)}.btn-secondary:hover{background:var(--navy2)}.btn-ghost{background:#fff;color:var(--navy);border:1px solid #cfd6e0}.btn-ghost:hover{background:#f1f4f9}
		.alert{padding:12px 14px;border-radius:8px;margin-bottom:14px}.error{background:#fdecec;color:#9b1c1c;border:1px solid #f5c2c2}.success{background:#e8f7ee;color:#12703a;border:1px solid #b9e6ca}.steps{background:#eef3f9;border:1px solid #cdddf7;color:#14315c}.steps ol{margin:0;padding-left:20px}.check{font-size:13px;color:var(--muted);display:inline-flex;align-items:center;gap:6px;font-weight:400}.token-line{display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap}.token-line .field{flex:1;min-width:260px}table.rel{width:100%;border-collapse:collapse;font-size:14px}table.rel th,table.rel td{text-align:left;padding:8px 10px;border-bottom:1px solid #eef1f6}table.rel th{color:var(--navy);font-size:12px;text-transform:uppercase;letter-spacing:.4px}footer{color:var(--muted);font-size:12px;margin-top:18px;text-align:center}
		@media (max-width:560px){.hero{padding:18px 16px 32px}.hero-logo{height:64px}.hero-by{right:16px}}
	</style>
</head>
<body>
<div class="wrap">
	<header class="hero">
		<div class="hero-top">
			<img class="hero-logo" src="img/gitpublising_sinfondo.png" alt="Publicador de plugins">
			<span class="hero-by"><a href="https://mayquiperu.com" target="_blank" rel="noopener">by mayquiperu.com</a></span>
		</div>
		<p>Crea una release en GitHub y sube tu ZIP, sin comandos.</p>
	</header>

	<?php if ($error): ?>
		<div class="alert error"><?php echo $error; ?></div>
	<?php endif; ?>

	<?php if (!empty($steps)): ?>
		<div class="alert steps"><ol><?php foreach ($steps as $step) : ?><li><?php echo $step; ?></li><?php endforeach; ?></ol></div>
	<?php endif; ?>

	<?php if ($result && $result['asset_url']): ?>
		<div class="alert success">
			<strong>¡Publicado correctamente!</strong><br>
			<a href="<?php echo esc($result['release_url']); ?>" target="_blank" rel="noopener">Ver release en GitHub</a>
			· <a href="<?php echo esc($result['asset_url']); ?>" target="_blank" rel="noopener">Descargar ZIP</a>
			<br>El actualizador de WordPress ya puede encontrarla (puede tardar hasta 12 horas por caché).
		</div>
	<?php elseif ($result && $result['release_url']): ?>
		<div class="alert error">La release se creó, pero el ZIP no se subió. <a href="<?php echo esc($result['release_url']); ?>" target="_blank" rel="noopener">Revisar release</a>.</div>
	<?php endif; ?>

	<?php if (isset($_GET['saved']) && 'token' === $_GET['saved']): ?>
		<div class="alert success">Token guardado correctamente en este PC.</div>
	<?php endif; ?>

	<section class="card">
		<h3 style="margin-top:0;color:var(--navy);">Tus repositorios</h3>
		<?php if ('' === (string) ($config['token'] ?? '')): ?>
			<p class="hint" style="margin-top:0;">Pega tu token más abajo y marca <strong>Guardar token</strong>: aquí aparecerán tus repositorios.</p>
		<?php elseif (!empty($my_repos['error'])): ?>
			<div class="alert error"><?php echo esc($my_repos['error']); ?></div>
		<?php elseif (empty($my_repos['repos'])): ?>
			<p class="hint" style="margin-top:0;">No tienes repositorios todavía.</p>
		<?php else: ?>
			<div class="chips">
				<?php foreach ($my_repos['repos'] as $repoChip) :
					$chipFull = (string) $repoChip['full'];
					$chipOn   = ($chipFull === (string) $values['owner'] . '/' . (string) $values['repo']);
					?>
					<a class="chip<?php echo $chipOn ? ' chip-on' : ''; ?>" href="<?php echo esc(url_with('index.php', array('sel' => $chipFull))); ?>" data-repo="<?php echo esc($chipFull); ?>">
						<strong><?php echo esc($repoChip['name']); ?></strong>
						<span><?php echo $repoChip['private'] ? 'privado' : 'público'; ?><?php echo '' !== (string) $repoChip['pushed'] ? ' · ' . esc(substr((string) $repoChip['pushed'], 0, 10)) : ''; ?></span>
					</a>
				<?php endforeach; ?>
			</div>
			<div class="hint">Haz clic en uno: se rellena el usuario, el repositorio y sus releases, listo para subir la actualización.</div>
		<?php endif; ?>
	</section>

	<form method="post" enctype="multipart/form-data" class="card">
		<div class="token-line">
			<div class="field">
				<label for="token">Token de GitHub</label>
				<input type="password" id="token" name="token" autocomplete="off" placeholder="<?php echo !empty($config['token']) ? 'Hay un token guardado: déjalo vacío para usarlo' : 'Pega tu token'; ?>">
				<div class="hint">Permisos: <code>repo</code> y <code>workflow</code>. Añade <code>delete_repo</code> si quieres borrar repositorios desde aquí. <a href="https://github.com/settings/tokens/new" target="_blank" rel="noopener">Crear token</a></div>
				<?php if (!empty($config['token'])): ?>
					<div class="hint" style="color:#12703a;font-weight:700;">✓ Token guardado y activo. El campo queda vacío por seguridad, pero se usará automáticamente.</div>
				<?php endif; ?>
			</div>
			<label class="check"><input type="checkbox" name="remember_token" value="1" <?php echo !empty($config['token']) ? 'checked' : ''; ?>> Guardar token en este PC</label>
		</div>

		<div class="field">
			<label for="existing_release">Release existente</label>
			<div class="release-line">
				<select id="existing_release">
					<option value="">— Nueva release: rellena los campos de abajo —</option>
					<?php foreach ($selector['releases'] as $rel) :
						$selAsset = '';
						$selSize  = 0;
						foreach ((array) $rel['assets'] as $assetOpt) {
							if (preg_match('/\.zip$/i', (string) $assetOpt['name'])) {
								$selAsset = (string) $assetOpt['name'];
								$selSize  = (int) $assetOpt['size'];
								break;
							}
						}
						if ('' === $selAsset && !empty($rel['assets'])) {
							$selAsset = (string) $rel['assets'][0]['name'];
							$selSize  = (int) $rel['assets'][0]['size'];
						}
						?>
						<option value="<?php echo esc($rel['tag']); ?>" data-name="<?php echo esc($rel['name']); ?>" data-asset="<?php echo esc($selAsset); ?>" data-notes="<?php echo esc($rel['body']); ?>"><?php echo esc($rel['tag']); ?><?php echo '' !== $rel['name'] ? ' · ' . esc($rel['name']) : ''; ?><?php echo '' !== $selAsset ? ' · ' . esc($selAsset) : ' · sin ZIP'; ?><?php echo $selSize > 0 ? ' (' . esc(number_format($selSize / 1024)) . ' KB)' : ''; ?></option>
					<?php endforeach; ?>
				</select>
				<button class="btn btn-ghost" type="button" id="reload_releases">Recargar</button>
			</div>
			<input type="hidden" name="existing_tag" id="existing_tag" value="">
			<?php if (!empty($selector['error'])) : ?>
				<div class="hint" id="release_hint">No pude cargar las releases: <?php echo esc($selector['error']); ?></div>
			<?php elseif (empty($selector['releases'])) : ?>
				<div class="hint" id="release_hint">Este repositorio no tiene releases todavía (o falta el token guardado).</div>
			<?php else : ?>
				<div class="hint" id="release_hint">Al elegir una release se rellenan versión, título, nombre del ZIP y notas, y se marca <strong>«Reemplazar»</strong> solo. Solo tendrás que elegir el archivo.</div>
			<?php endif; ?>
		</div>

		<div class="grid">
			<div class="field">
				<label for="owner">Usuario u organización</label>
				<input type="text" id="owner" name="owner" value="<?php echo esc($values['owner']); ?>" required>
			</div>
			<div class="field">
				<label for="repo">Repositorio</label>
				<input type="text" id="repo" name="repo" list="repos" value="<?php echo esc($values['repo']); ?>" required>
				<datalist id="repos">
					<option value="orderhub"></option>
					<option value="ge-buscador"></option>
					<option value="searchhub"></option>
					<option value="checkouthub"></option>
					<option value="cookieshub"></option>
				</datalist>
				<div class="hint">Un repositorio por plugin. Ejemplos: <code>orderhub</code>, <code>ge-buscador</code>, <code>checkouthub</code>.</div>
			</div>
		</div>

		<div class="field">
			<label for="description">Descripción del repositorio (opcional)</label>
			<input type="text" id="description" name="description" placeholder="Plugin OrderHub para WooCommerce">
			<div class="hint">Se usa si pulsas <strong>Crear repositorio</strong>. <label class="check"><input type="checkbox" name="repo_public" value="1" checked> Repositorio público (necesario para el actualizador)</label></div>
		</div>

		<div class="grid">
			<div class="field">
				<label for="tag">Versión / etiqueta</label>
				<input type="text" id="tag" name="tag" value="<?php echo esc($values['tag']); ?>" placeholder="v1.0.0" required>
				<div class="hint">Nueva: <code>v1.4.1</code>. Si eliges una release existente arriba, se reutiliza sin crear otra.</div>
			</div>
			<div class="field">
				<label for="name">Título de la release (opcional)</label>
				<input type="text" id="name" name="name" value="<?php echo esc($values['name']); ?>" placeholder="OrderHub v1.6.4">
			</div>
		</div>

		<div class="field">
			<label for="notes">Notas de la release (opcional)</label>
			<textarea id="notes" name="notes" rows="4" placeholder="Qué cambió en esta versión..."><?php echo esc($values['notes']); ?></textarea>
		</div>

		<div class="grid">
			<div class="field">
				<label for="zip">Archivo ZIP del plugin</label>
				<input type="file" id="zip" name="zip" accept=".zip,application/zip" required>
				<div class="hint">Debe contener la carpeta del plugin en su raíz (<code>orderhub/</code>, <code>searchhub/</code>, <code>peru-ubigeo-checkout/</code>…).</div>
			</div>
			<div class="field">
				<label for="asset_name">Nombre del archivo en GitHub (opcional)</label>
				<input type="text" id="asset_name" name="asset_name" value="<?php echo esc($values['asset_name']); ?>" placeholder="orderhub.zip">
				<div class="hint">OrderHub: <code>orderhub.zip</code>. SearchHub: <code>searchhub-v1.4.1.zip</code> o <code>searchhub.zip</code>. CheckoutHub: <code>checkouthub.zip</code>. Los acentos, espacios y símbolos se corrigen solos.</div>
				<label class="check" style="margin-top:8px;"><input type="checkbox" id="replace_asset" name="replace_asset" value="1"> Reemplazar el ZIP si ya existe en la release</label>
				<label class="check" style="margin-top:6px;"><input type="checkbox" name="sync_code" value="1" checked> Subir también el código del ZIP al repositorio</label>
				<label class="check" style="margin-top:6px;"><input type="checkbox" name="add_logo" value="1" checked> Añadir el logo al README.md</label>
				<div class="hint">Commitea los archivos del ZIP en la rama por defecto (un solo commit) y mueve la etiqueta al commit nuevo, así el «Source code (zip)» de GitHub lleva el código. Solo añade o actualiza archivos: no borra ninguno.</div>
			</div>
		</div>

		<button class="btn" type="submit" name="action" value="publish" id="publish_btn">Crear release y subir ZIP</button>
		<button class="btn btn-secondary" type="submit" name="action" value="check_token" formnovalidate>Comprobar token</button>
		<button class="btn btn-secondary" type="submit" name="action" value="create_repo" formnovalidate>Crear repositorio</button>
		<button class="btn btn-secondary" type="submit" name="action" value="save_token" formnovalidate>Guardar token</button>
	</form>

	<section class="card">
		<h3 style="margin-top:0;color:var(--navy);">Gestionar repositorios</h3>
		<p class="hint" style="margin-top:0;">Borra aquí uno que ya no uses. Para subir una actualización, usa los de arriba.</p>
		<?php if (empty($my_repos)): ?>
			<p class="hint">Guarda el token para gestionar tus repositorios.</p>
		<?php else: ?>
			<?php if (!empty($my_repos['error'])): ?>
				<div class="alert error"><?php echo esc($my_repos['error']); ?></div>
			<?php elseif (empty($my_repos['repos'])): ?>
				<p class="hint">No tienes repositorios todavía.</p>
			<?php else: ?>
				<table class="rel">
					<thead><tr><th>Repositorio</th><th>Visibilidad</th><th></th></tr></thead>
					<tbody>
						<?php foreach ($my_repos['repos'] as $repo) : ?>
							<tr>
								<td><a href="<?php echo esc($repo['url']); ?>" target="_blank" rel="noopener"><code><?php echo esc($repo['full']); ?></code></a></td>
								<td><?php echo $repo['private'] ? 'privado' : 'público'; ?></td>
								<td>
									<a class="btn btn-ghost" href="<?php echo esc(url_with('index.php', array('list' => '1', 'owner' => explode('/', $repo['full'])[0], 'repo' => $repo['name']))); ?>">Releases</a>
									<form method="post" style="display:inline" onsubmit="return confirm('Se borrará \'<?php echo esc($repo['full']); ?>\' con todo su contenido. ¿Continuar?');">
										<input type="hidden" name="action" value="delete_repo" />
										<input type="hidden" name="owner" value="<?php echo esc(explode('/', $repo['full'])[0]); ?>" />
										<input type="hidden" name="repo" value="<?php echo esc($repo['name']); ?>" />
										<button class="btn btn-ghost" type="submit" style="color:#b23;">Borrar repo</button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		<?php endif; ?>
	</section>

	<section class="card">
		<h3 style="margin-top:0;color:var(--navy);">Releases publicadas</h3>
		<form method="get" class="grid" style="align-items:end;">
			<div class="field" style="margin:0;">
				<label for="list-owner">Usuario</label>
				<input type="text" id="list-owner" name="owner" value="<?php echo esc($values['owner']); ?>">
			</div>
			<div class="field" style="margin:0;">
				<label for="list-repo">Repositorio</label>
				<input type="text" id="list-repo" name="repo" value="<?php echo esc($values['repo']); ?>">
			</div>
			<div class="field" style="margin:0;">
				<button class="btn btn-ghost" type="submit" name="list" value="1">Ver releases y archivos</button>
			</div>
		</form>

		<?php if (!empty($listing)): ?>
			<?php if (!empty($listing['error'])): ?>
				<div class="alert error"><?php echo esc($listing['error']); ?></div>
			<?php elseif (empty($listing['releases'])): ?>
				<p class="hint">Ese repositorio todavía no tiene releases.</p>
			<?php else: ?>
				<table class="rel">
					<thead><tr><th>Etiqueta</th><th>Título</th><th>Archivos</th></tr></thead>
					<tbody>
						<?php foreach ($listing['releases'] as $rel) : ?>
							<tr>
								<td><a href="<?php echo esc($rel['url']); ?>" target="_blank" rel="noopener"><code><?php echo esc($rel['tag']); ?></code></a></td>
								<td><?php echo esc($rel['name']); ?><?php echo $rel['draft'] ? ' <em>(borrador)</em>' : ''; ?></td>
								<td>
									<?php if (empty($rel['assets'])) : ?>
										<strong style="color:#b23;">sin ZIP</strong>
									<?php else : ?>
										<?php foreach ($rel['assets'] as $asset) : ?>
											<a href="<?php echo esc($asset['url']); ?>" target="_blank" rel="noopener"><?php echo esc($asset['name']); ?></a> (<?php echo esc(number_format($asset['size'] / 1024)); ?> KB)
											<form method="post" style="display:inline" onsubmit="return confirm('¿Borrar <?php echo esc($asset['name']); ?> de esta release?');">
												<input type="hidden" name="action" value="delete_asset" />
												<input type="hidden" name="owner" value="<?php echo esc($values['owner']); ?>" />
												<input type="hidden" name="repo" value="<?php echo esc($values['repo']); ?>" />
												<input type="hidden" name="tag" value="<?php echo esc($rel['tag']); ?>" />
												<input type="hidden" name="asset" value="<?php echo esc($asset['name']); ?>" />
												<button class="btn btn-ghost" type="submit" style="padding:2px 10px;font-size:12px;">Borrar</button>
											</form><br>
										<?php endforeach; ?>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		<?php endif; ?>
	</section>

	<?php if (!empty($config['token'])): ?>
		<form method="post" onsubmit="return confirm('¿Quitar el token guardado en este PC?');">
			<input type="hidden" name="action" value="forget">
			<button class="btn btn-ghost" type="submit">Olvidar token guardado</button>
		</form>
	<?php endif; ?>

	<footer>
		Uso local en tu PC. El token, si decides guardarlo, se almacena en <code><?php echo esc($configFile); ?></code> con permisos 0600.<br>
		Registro de operaciones: <code><?php echo esc($logFile); ?></code>. No subas esta herramienta a producción ni compartas tu token.
	</footer>
</div>
<script>
(function () {
	var sel     = document.getElementById('existing_release');
	var hidden  = document.getElementById('existing_tag');
	var btn     = document.getElementById('publish_btn');
	var reload  = document.getElementById('reload_releases');
	if (!sel || !hidden || !btn) return;

	function fill(id, value) {
		var el = document.getElementById(id);
		if (el && value) { el.value = value; }
	}

	function apply() {
		var opt = sel.options[sel.selectedIndex];
		var tag = opt ? opt.value : '';
		if (!tag) {
			hidden.value = '';
			btn.textContent = 'Crear release y subir ZIP';
			return;
		}
		fill('tag', tag);
		fill('name', opt.getAttribute('data-name'));
		fill('asset_name', opt.getAttribute('data-asset'));
		fill('notes', opt.getAttribute('data-notes'));

		var asset = opt.getAttribute('data-asset');
		var rep   = document.getElementById('replace_asset');
		if (rep && asset) { rep.checked = true; }

		hidden.value = tag;
		btn.textContent = 'Subir ZIP a esta release';
	}

	sel.addEventListener('change', apply);
	apply();

	// -----------------------------------------------------------------
	// Repositorios: al hacer clic se rellena el formulario y se cargan
	// las releases de ese repositorio sin recargar la página.
	// -----------------------------------------------------------------
	var ownerInput = document.getElementById('owner');
	var repoInput  = document.getElementById('repo');

	function setField(id, value) {
		var el = document.getElementById(id);
		if (el) { el.value = value; }
	}

	function clearRelease() {
		setField('tag', '');
		setField('name', '');
		setField('notes', '');
		setField('asset_name', '');
		var rep = document.getElementById('replace_asset');
		if (rep) { rep.checked = false; }
		hidden.value = '';
		btn.textContent = 'Crear release y subir ZIP';
	}

	function optionElement(rel) {
		var assets = rel.assets || [];
		var asset = '', size = 0, i;
		for (i = 0; i < assets.length; i++) {
			if (/\.zip$/i.test(assets[i].name || '')) { asset = assets[i].name || ''; size = assets[i].size || 0; break; }
		}
		if (!asset && assets.length) { asset = assets[0].name || ''; size = assets[0].size || 0; }

		var opt = document.createElement('option');
		opt.value = rel.tag || '';
		opt.setAttribute('data-name', rel.name || '');
		opt.setAttribute('data-asset', asset);
		opt.setAttribute('data-notes', rel.body || '');
		opt.textContent = (rel.tag || '')
			+ (rel.name ? ' · ' + rel.name : '')
			+ (asset ? ' · ' + asset : ' · sin ZIP')
			+ (size > 0 ? ' (' + Math.round(size / 1024) + ' KB)' : '');
		return opt;
	}

	function renderReleases(data) {
		while (sel.options.length > 1) { sel.remove(1); }
		var rels = (data && data.releases) || [];
		for (var i = 0; i < rels.length; i++) { sel.appendChild(optionElement(rels[i])); }

		hidden.value = '';
		btn.textContent = 'Crear release y subir ZIP';

		var hint = document.getElementById('release_hint');
		if (hint) {
			if (rels.length) {
				hint.innerHTML = 'Al elegir una release se rellenan versión, título, nombre del ZIP y notas, y se marca <strong>«Reemplazar»</strong> solo. Solo tendrás que elegir el archivo.';
			} else if (data && data.error) {
				hint.textContent = data.error;
			} else {
				hint.textContent = 'Ese repositorio no tiene releases todavía: al publicar se creará una nueva.';
			}
		}
	}

	function loadReleases(owner, repo, autofill) {
		fetch('index.php?json=releases&owner=' + encodeURIComponent(owner) + '&repo=' + encodeURIComponent(repo))
			.then(function (r) { return r.json(); })
			.then(function (data) {
				renderReleases(data);
				if (autofill && data && data.releases && data.releases.length) {
					sel.selectedIndex = 1;
					apply();
				}
			})
			.catch(function () {
				renderReleases({ error: 'No se pudieron cargar las releases.', releases: [] });
			});
	}

	var chips = document.querySelectorAll('.chip[data-repo]');
	Array.prototype.forEach.call(chips, function (chip) {
		chip.addEventListener('click', function (e) {
			e.preventDefault();
			var full = chip.getAttribute('data-repo') || '';
			var at = full.indexOf('/');
			if (at < 1) { return; }

			var newOwner = full.slice(0, at);
			var newRepo  = full.slice(at + 1);
			var changed  = (!ownerInput || ownerInput.value !== newOwner || !repoInput || repoInput.value !== newRepo);

			if (ownerInput) { ownerInput.value = newOwner; }
			if (repoInput) { repoInput.value = newRepo; }
			if (changed) { clearRelease(); }

			Array.prototype.forEach.call(chips, function (c) { c.classList.remove('chip-on'); });
			chip.classList.add('chip-on');

			loadReleases(newOwner, newRepo, true);
		});
	});

	// Si escriben el repositorio a mano, se actualiza la lista de releases.
	function onRepoChange() {
		if (!ownerInput || !repoInput) { return; }
		var o = ownerInput.value.replace(/^\s+|\s+$/g, '');
		var r = repoInput.value.replace(/^\s+|\s+$/g, '');
		if (o && r) { loadReleases(o, r, false); }
	}
	if (ownerInput) { ownerInput.addEventListener('change', onRepoChange); }
	if (repoInput) { repoInput.addEventListener('change', onRepoChange); }

	if (reload) {
		reload.addEventListener('click', function () {
			if (ownerInput && repoInput && ownerInput.value.replace(/^\s+|\s+$/g, '') && repoInput.value.replace(/^\s+|\s+$/g, '')) {
				onRepoChange();
			} else {
				location.reload();
			}
		});
	}
})();
</script>
</body>
</html>
