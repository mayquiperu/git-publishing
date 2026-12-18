<p align="center">
  <img src="img/gitpublising_sinfondo.png" alt="Git Publishing" width="170">
</p>

<h1 align="center">Git Publishing</h1>

<p align="center">
  Mini herramienta para publicar un ZIP en una <b>GitHub Release</b> sin usar comandos.<br>
  Funciona en <b>Windows</b>, <b>macOS</b> y <b>Linux</b>.
</p>

## Descarga

**[⬇️ Descargar para tu sistema](https://github.com/mayquiperu/github-publisher/releases/latest)**

| Archivo | Sistema |
| --- | --- |
| `publicador-windows-x64.zip` | Windows 10/11 (64 bits) |
| `publicador-macos-aarch64.zip` | macOS Apple Silicon (M1 o posterior) |
| `publicador-macos-x86_64.zip` | macOS Intel |
| `publicador-linux-x64.zip` | Linux 64 bits |

Descomprime y haz doble clic. **No necesita XAMPP, Apache ni instalar PHP**: cada paquete trae su propio PHP ya configurado. Las instrucciones completas van dentro, en `LEEME.txt`.

> **Windows:** si `Publicador.bat` avisa de que PHP no pudo arrancar, falta el [Microsoft Visual C++ Redistributable x64](https://aka.ms/vs/17/release/vc_redist.x64.exe).
>
> **macOS:** si el sistema bloquea `Publicador.command`, clic derecho → **Abrir**.

## Cómo abrirla desde el código

### Aplicación de Linux (sin XAMPP)

```bash
cd /opt/lampp/htdocs/github-publisher
./publicador
```

Arranca el servidor PHP integrado en `http://127.0.0.1:8123` y abre el navegador. No necesita Apache ni XAMPP, solo PHP 8 (`sudo apt install php-cli`).

| Comando | Qué hace |
| --- | --- |
| `./publicador` | Arranca (si no lo está) y abre el navegador |
| `./publicador --stop` | Detiene el servidor |
| `./publicador --restart` | Reinicia |
| `./publicador --status` | Muestra si está en marcha |
| `./publicador --port 9000` | Usa otro puerto (o la variable `GITHUB_PUBLISHER_PORT`) |
| `./publicador --no-browser` | No abre el navegador |
| `./publicador --help` | Ayuda |

- **Token y ajustes:** `~/.config/github-publisher/config.json` (permisos 0600). *Primera vez:* pega el token en el navegador y marca **Guardar token** — el de XAMPP pertenece a otro usuario y no se puede leer desde tu cuenta.
- **Registro de operaciones:** `~/.config/github-publisher/log.txt`. **Salida del servidor:** `~/.local/state/github-publisher/server.log`.
- **Menú de aplicaciones:** aparece como *Publicador de plugins* (lanzador en `~/.local/share/applications/publicador-plugins.desktop`). Para quitarlo, borra ese archivo.

### Desde XAMPP (la de siempre)

Con XAMPP/Apache encendido, abre:

**http://localhost:8080/github-publisher/**

Sigue guardando el token en `/opt/lampp/var/github-publisher/config.json`. Las dos formas pueden estar abiertas a la vez: cada una usa su configuración.

## Uso

1. Crea un token en https://github.com/settings/tokens/new con permisos **`repo`** y **`workflow`**.
2. Pega el token en el formulario. Si marcas **Guardar token en este PC**, no tendrás que volver a escribirlo.
3. Si el plugin todavía no tiene repositorio, escribe su nombre y pulsa **Crear repositorio**. Se creará público y con un commit inicial (necesario para poder crear releases).
4. Rellena propietario (`mayquiperu`), repositorio, versión (`vX.Y.Z`) y el ZIP.
5. Pulsa **Crear release y subir ZIP**.

La herramienta crea la release si no existe y sube el ZIP como asset. Si el asset ya existe, GitHub lo rechazará: bórralo en la release o usa otro nombre/versión, o marca **Reemplazar el ZIP si ya existe en la release**.

### Elegir el repositorio con un clic

Arriba del formulario aparecen tus repositorios (se cargan solos cuando hay token guardado, ordenados por última actividad). Al pulsar uno:

- se rellena **Usuario u organización** y **Repositorio**;
- se cargan las releases de ese repositorio en **Release existente**, sin recargar la página;
- se elige la más reciente y se marcan **Reemplazar** y **Subir ZIP a esta release**.

Solo queda escoger el ZIP. El repositorio elegido queda resaltado en naranja y se recuerda para la próxima vez. Si cambias el repositorio escribiendo a mano en los campos, la lista de releases se actualiza sola.

### Actualizar una release que ya existe

En el desplegable **Release existente** elige la versión que quieres actualizar y el formulario se rellena solo con:

- la versión (etiqueta) y el título que ya tiene,
- el nombre del asset que ya está publicado (para que el reemplazo funcione),
- las notas de esa release,
- y la casilla **Reemplazar el ZIP**, marcada automáticamente.

El botón cambia a **Subir ZIP a esta release**: solo queda elegir el archivo y pulsar. Al publicar:

1. Se localiza la release por su etiqueta **sin intentar crear otra**.
2. Se actualizan título y notas si los has cambiado en el formulario.
3. Se borra el asset anterior y se sube el nuevo.
4. Con **Subir también el código del ZIP al repositorio** marcado, se commitea el código y se mueve la etiqueta al commit nuevo.

Versión, título, notas y nombre del asset quedan guardados para la próxima vez: no tendrás que volver a rellenarlos. Si cambias el desplegable a **Nueva release** y escribes una etiqueta que no existe, se crea una release nueva.

### El código también va al repositorio

Con la casilla **Subir también el código del ZIP al repositorio** marcada (viene marcada por defecto), además del asset la herramienta:

1. Lee el ZIP y quita la carpeta raíz (`searchhub/`, `orderhub/`…) para dejar los archivos en la raíz del repositorio.
2. Los commitea **en una sola petición** en la rama por defecto: los textos van en el propio árbol y solo los binarios (imágenes) crean su blob.
3. **Mueve la etiqueta** de la release (`vX.Y.Z`) al commit nuevo, así el «Source code (zip)» que genera GitHub ya lleva el plugin.
4. **Añade el logo al README.md**: busca la imagen en `assets/img/` (la que lleva «logo» en el nombre y empieza por el nombre del repositorio, descartando los logos blancos, que no se ven sobre fondo blanco), la pone arriba del todo y, si el plugin no trae README, crea uno con el nombre y la descripción de su cabecera. Se desmarca con **Añadir el logo al README.md**.

Detalles a tener en cuenta:

- Solo **añade o actualiza**: nunca borra archivos (el ZIP no siempre lleva todo lo que hay en el repo, p. ej. `.github/workflows`).
- Es **idempotente**: si el repositorio ya tiene exactamente esos archivos, no crea un commit vacío.
- Reintenta automáticamente cuando GitHub corta la conexión por límite de peticiones.
- El repositorio queda con un commit que **no** tienes en tu git local: la próxima vez que hagas `git push` desde la carpeta del plugin, ejecuta antes `git pull --rebase`.

Puedes crear **un repositorio por plugin** directamente desde el formulario con el botón **Crear repositorio**. El campo **Repositorio** es el nombre que tendrá en GitHub, no el nombre visible del plugin. Para el actualizador debe coincidir con el repositorio configurado en el header del plugin (`OrderHub Repo` o `SearchHub Repo`).

## Nombres importantes para el actualizador

- **OrderHub:** asset `orderhub.zip`, con carpeta raíz `orderhub/`.
- **SearchHub:** asset `searchhub-vX.Y.Z.zip` o `searchhub.zip`, con carpeta raíz `searchhub/`.

El repositorio debe ser **público** para que el actualizador actual de WordPress pueda consultarlo sin token.

## Compartir la herramienta (paquetes portátiles)

`./empaquetar.sh` descarga el PHP de cada plataforma y arma un ZIP por sistema dentro de `dist/`:

| ZIP | Sistema | Tamaño aprox. |
| --- | --- | --- |
| `publicador-windows-x64.zip` | Windows 10/11 (64 bits) | 32 MB |
| `publicador-macos-aarch64.zip` | macOS Apple Silicon (M1 o posterior) | 15 MB |
| `publicador-macos-x86_64.zip` | macOS Intel | 16 MB |
| `publicador-linux-x64.zip` | Linux 64 bits | 13 MB |

Cada ZIP lleva dentro `index.php`, `img/`, la carpeta `php/` con su PHP ya configurado y su lanzador:

- **Windows:** doble clic en `Publicador.bat`.
- **macOS:** doble clic en `Publicador.command`. Si macOS lo bloquea por venir de internet: clic derecho → **Abrir**, o `xattr -d com.apple.quarantine Publicador.command`.
- **Linux:** doble clic en `publicador`.

Quien lo recibe no necesita XAMPP, ni Apache, ni instalar PHP: descomprime y arranca. Las instrucciones completas van dentro en `LEEME.txt`.

```bash
./empaquetar.sh              # los cuatro paquetes
./empaquetar.sh windows      # solo uno
./empaquetar.sh --limpiar    # borra dist/ y .php-cache/
```

Los ZIP se regeneran sin volver a descargar nada: el PHP queda cacheado en `.php-cache/`.

- **Windows:** si `Publicador.bat` avisa que PHP no pudo arrancar, falta el [VC++ Redistributable x64](https://aka.ms/vs/17/release/vc_redist.x64.exe). Es lo único que hay que instalar.
- `dist/` y `.php-cache/` son artefactos de construcción: **no los subas a un repositorio ni los expongas** si sirves la herramienta desde Apache.

## Seguridad

- Es una herramienta para usar **solo en tu PC**. No la subas a producción.
- El token guardado se almacena en `~/.config/github-publisher/config.json` (aplicación de Linux) o en `/opt/lampp/var/github-publisher/config.json` (versión de XAMPP), siempre con permisos `0600`.
- El servidor de la aplicación escucha solo en `127.0.0.1`: no es accesible desde la red.
- Puedes borrarlo con el botón **Olvidar token guardado**.
- No compartas tu token ni lo incluyas en repositorios.
