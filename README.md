# FD Expres · AP04 · Entorno de test

Proyecto de la práctica **AP04 (RA3)** del grupo **ASIXc2C**: Faiver, Daniel y Elian.

Este repositorio tiene todo lo necesario para desplegar el entorno de test del **Ejercicio 2**: el WordPress de FD Expres con el plugin **FDExpres Sentiment**, que analiza el sentimiento de los comentarios con una IA local (Ollama) y publica una respuesta automática.

Lo hemos probado en una máquina virtual Ubuntu 24 de **ISARD**.

## Arquitectura

Una sola máquina virtual con 4 contenedores en una red interna de Docker:

| Servicio | Imagen | Qué hace |
| --- | --- | --- |
| `proxy` | `nginx:stable-alpine` | Proxy inverso. Es el **único** servicio con un puerto publicado (80) |
| `wordpress` | `faiver12/fdexpres-cms:1.0.0` | Nuestra imagen propia: WordPress + el plugin + WP-CLI. Funciona con el usuario `www-data` en el puerto 8080 |
| `db` | `mariadb:11` | Base de datos de WordPress. Los datos se guardan en el volumen `db_data` |
| `ollama` | `ollama/ollama` | IA local con el modelo `qwen3:0.6b`. Los modelos se guardan en el volumen `ollama_data` |

```
Navegador ──HTTP :80──▶ proxy (Nginx) ──:8080──▶ wordpress ──▶ db (MariaDB)
                                                     └──────▶ ollama (IA)
```

## Archivos del repositorio

```
fdexpres-ap04/
├── Dockerfile               # cómo se construye nuestra imagen
├── fdx-entrypoint.sh        # activa el plugin cuando WordPress ya está instalado
├── .dockerignore            # lo que NO entra en la imagen (.env, .git, compose...)
├── .gitignore               # el .env no se sube a GitHub
├── .gitattributes           # los .sh siempre con finales de línea de Linux
├── .env.example             # plantilla de variables, sin datos reales
├── docker-compose.yml       # los 4 servicios del entorno de test
├── nginx/
│   └── default.conf         # configuración del proxy inverso
└── plugin/
    └── fdexpres-sentiment/  # plugin de análisis de sentimiento (Ejercicio 1)
```

## Requisitos

- Docker y el plugin Docker Compose.
- Conexión a internet en la máquina, para descargar las imágenes y el modelo de IA.
- Unos 4 GB de RAM y 20 GB de disco libres (sobre todo para Ollama).

## Cómo ponerlo en marcha

**1. Clonar el repositorio**

```bash
git clone https://github.com/faiversalas7e6/fdexpres-ap04.git
cd fdexpres-ap04
```

**2. Crear el archivo `.env`**

```bash
cp .env.example .env
nano .env        # poner el usuario de DockerHub y contraseñas nuevas
chmod 600 .env   # solo nuestro usuario lo puede leer
```

En las contraseñas es mejor usar solo letras y números (se pueden generar con `openssl rand -hex 16`).

**3. Solo en ISARD: permitir el puerto 80**

En ISARD Docker funciona en modo *rootless* y no deja usar puertos por debajo del 1024. Lo arreglamos así (una sola vez):

```bash
echo 'net.ipv4.ip_unprivileged_port_start=80' | sudo tee /etc/sysctl.d/99-puerto80.conf
sudo sysctl --system
```

**4. Levantar los contenedores**

```bash
docker compose up -d
docker compose ps      # los 4 servicios tienen que salir "Up"
```

**5. Descargar el modelo de IA** (solo la primera vez)

```bash
docker compose exec ollama ollama pull qwen3:0.6b
```

**6. Instalar WordPress**

Abrir `http://IP_DE_LA_VM/` en el navegador (con **http**, no https) y completar el asistente. Al terminar, el plugin se activa solo. Se puede comprobar con:

```bash
docker compose logs wordpress | grep fdx
# [fdx] Plugin fdexpres-sentiment activado
```

## Construir la imagen propia

La imagen ya está en DockerHub, pero si cambiamos el plugin o el Dockerfile hay que volver a construirla y subirla:

```bash
docker build -t faiver12/fdexpres-cms:1.0.0 .
docker login -u faiver12
docker push faiver12/fdexpres-cms:1.0.0
docker compose up -d --force-recreate --renew-anon-volumes wordpress
```

El último comando recrea WordPress para que coja la imagen nueva. No borra la base de datos.

## Buenas prácticas del Dockerfile

- **Imagen base oficial:** `wordpress:php8.3-apache`, la misma que en desarrollo.
- **Pocas capas:** todos los cambios que necesitan root van en un solo `RUN`.
- **`.dockerignore`:** el `.env`, `.git` y los compose no entran en la imagen.
- **Usuario no-root:** todo se ejecuta como `www-data`, y Apache escucha en el 8080.
- **Variables de entorno:** no hay ninguna contraseña en la imagen, se pasan desde el `.env`.
- **Etiquetado:** usamos la versión `1.0.0` y no `latest`.

## Comandos útiles

| Para qué | Comando |
| --- | --- |
| Ver el estado | `docker compose ps` |
| Ver los logs de WordPress | `docker compose logs wordpress` |
| Parar sin borrar nada | `docker compose stop` |
| Volver a arrancar | `docker compose up -d` |
| Borrar los contenedores (los datos se quedan) | `docker compose down` |

**No usar nunca `docker compose down -v`**: borra los volúmenes y se pierden la base de datos y el modelo de IA.

## Problemas que nos encontramos

| Problema | Solución |
| --- | --- |
| `cannot expose privileged port 80` | Permitir el puerto 80 con `sysctl` (paso 3) |
| El navegador no conecta | Escribir la dirección con `http://`, no con `https://` |
| El proxy sale `Restarting` (*host not found in upstream "wordpress"*) | `docker compose up -d --force-recreate proxy` |
| El plugin no se activa | Revisar que el plugin está en la carpeta `plugin/`, reconstruir la imagen y recrear WordPress |
| En el panel del plugin sale `código HTTP 404` | Falta descargar el modelo (paso 5) |

## Seguridad

El archivo `.env` tiene las contraseñas reales: **no se sube a GitHub** (está en `.gitignore`) y **no entra en la imagen** (está en `.dockerignore`). En el repositorio solo está la plantilla `.env.example`.
