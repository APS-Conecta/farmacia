# Farmacia

Vademécum de medicamentos del CESFAM con importación por etapas desde Excel o CSV — app Nextcloud 34.

[![Estado de CI](https://github.com/APS-Conecta/farmacia/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/APS-Conecta/farmacia/actions/workflows/ci.yml)
[![Última versión](https://img.shields.io/github/v/release/APS-Conecta/farmacia)](https://github.com/APS-Conecta/farmacia/releases/latest)
[![Licencia AGPL-3.0-or-later](https://img.shields.io/badge/licencia-AGPL--3.0--or--later-blue)](LICENSE)

![Captura de pantalla de Farmacia](https://aps-conecta.github.io/documentation/_images/farmacia.png)

## Qué hace

- Guarda la lista de medicamentos del CESFAM, cada uno con su producto comercial, fármaco (DCI), presentación, cobertura (GES, canales de abastece) e información de seguridad clínica (categoría FDA y nota de embarazo, nivel y nota de lactancia, ajuste renal, riesgo colinérgico en adulto mayor). No guarda datos de pacientes, cantidades ni vencimientos.
- Filtra la lista desde una franja superior: la búsqueda y las listas «Categoría», «Seguimiento», «Abastece», «Programa» y, bajo «Seguridad», «Embarazo», «Lactancia», «Ajuste renal (ERC)» y «Adulto mayor». Cada opción dice cuántos medicamentos tiene.
- Cualquier persona con sesión iniciada puede consultar la lista; solo la Jefatura de Farmacia, el Químico/a Farmacéutico/a y los administradores la modifican y la exportan. Retirar un medicamento no lo borra: quien edita lo encuentra al buscarlo y «Restaurar» lo devuelve a la lista.
- Importa la planilla, Excel (.xlsx, su primera hoja) o CSV, en dos fases: el lote se revisa fila por fila antes de aplicarse y se puede revertir después; el comando `occ farmacia:import` usa la misma importación. «Exportar planilla» descarga los medicamentos activos, en Excel o CSV, en una planilla que se puede volver a importar. La página de importación ofrece «Descargar plantilla vacía», un Excel con esas columnas y sin filas.
- «Imprimir», para toda cuenta: muestra las hojas reales, dice cuántas salen e imprime lo filtrado como «Tabla completa», «Tarjetas» o «Fichas completas», por categoría, en Carta u Oficio.
- Publica una API OCS en `/ocs/v2.php/apps/farmacia/api/v1/medicamentos` para que otras aplicaciones consulten, agreguen y actualicen medicamentos; su contrato es `openapi.json`, generado desde el controlador.

## Estructura

```text
.githooks/              hook local que bloquea archivos secretos en un commit
.github/                flujos de CI y de publicación de versiones
appinfo/                manifiesto de la aplicación (info.xml) y rutas
docs/                   decisiones (ADR), modelo de amenazas y guías para agentes
img/                    íconos de la aplicación
lib/                    servidor en PHP: controladores, servicios, mapeadores, migración y comando occ
scripts/                prueba de humo y generador de openapi.json
src/                    interfaz en Vue y copia de JavaScript de aps-common
templates/              plantilla PHP de la página
tests/                  pruebas unitarias y de integración de PHP, prueba de JavaScript y planilla de ejemplo
vendor/                 copia de PHP de aps-common
AGENTS.md               reglas de trabajo para agentes, en inglés
CHANGELOG.md            registro de cambios, en inglés
CONTEXT.md              vocabulario del dominio, en inglés
Makefile                estilo, pruebas, instancia de desarrollo, openapi.json y copias de aps-common
NOVEDADES.md            novedades de cada versión, en español
THIRD-PARTY-NOTICES.md  componentes de terceros del paquete y sus licencias
compose.dev.yaml        instancia desechable de Nextcloud 34 y PostgreSQL 18
openapi.json            contrato de la API OCS, generado desde el controlador
package.json            dependencias y scripts de JavaScript
```

## Requisitos

- Nextcloud 34 y PHP 8.2 a 8.5, que declara `appinfo/info.xml`.
- La instancia de desarrollo y la de CI usan PostgreSQL 18 (`compose.dev.yaml`).
- Para instalar a mano: `curl`, `signify-openbsd` (en otras distribuciones, `signify`), `sha256sum` y `tar`.
- Para desarrollar: Git, Docker con Compose, GNU Make y Node.js 20, 22 o 24 con npm (`engines` de `package.json`). PHP corre dentro de los contenedores (`Dockerfile.test`, `compose.dev.yaml`), así que la máquina no lo necesita.

## Instalación

**En la suite:** [gestion-aio](https://github.com/APS-Conecta/gestion-aio) instala Farmacia cuando se marca en «Aplicaciones opcionales», en el paso «Revisar» de su asistente.

**En un Nextcloud 34 existente**, desde la última versión firmada:

```bash
base=https://github.com/APS-Conecta/farmacia/releases/latest/download
curl -fsSL -O "$base/farmacia.tar.gz" -O "$base/info.xml" -O "$base/SHA256SUMS" -O "$base/SHA256SUMS.minisig"
curl -fsSL -O https://raw.githubusercontent.com/APS-Conecta/gestion-aio/main/aps/provisionador/apps.pub
signify-openbsd -V -p apps.pub -m SHA256SUMS -x SHA256SUMS.minisig
sha256sum -c SHA256SUMS
nc=/var/www/nextcloud    # la carpeta de Nextcloud
sudo tar -xzf farmacia.tar.gz -C "$nc/apps"
sudo chown -R www-data:www-data "$nc/apps/farmacia"
sudo -u www-data php "$nc/occ" app:enable farmacia
sudo systemctl restart apache2    # o el servicio PHP-FPM que sirva Nextcloud
```

La habilitación crea las tablas y siembra las 16 categorías terapéuticas; los canales de abastece empiezan vacíos, porque los define cada CESFAM. El reinicio hace falta donde APCu es la caché local: los procesos web guardan ahí las rutas durante una hora y responden 404 hasta reiniciarse.

## Inicio rápido de desarrollo

1. Clona `aps-common` junto a este repositorio: `git clone --depth 1 https://github.com/APS-Conecta/aps-common.git ../aps-common`.
2. Comprueba que las copias de `aps-common` están al día: `make aps-drift`.
3. Instala las dependencias de JavaScript: `npm ci`.
4. Corre las pruebas de JavaScript: `npm test`.
5. Compila `js/farmacia-main.js` y su aviso de licencias `js/farmacia-main.js.LICENSE.txt`: `npm run build`.
6. Revisa el estilo de JavaScript, PHP y shell, y corre las pruebas unitarias de PHP: `make test`.
7. Levanta la instancia desechable de Nextcloud 34 y PostgreSQL 18 en `http://localhost:8090` (`admin` / `admin`), que habilita la aplicación y reinicia los procesos web: `make instance-up`.
8. Revisa el cableado contra la instancia: `make smoke`.
9. Corre las pruebas de integración contra la misma instancia: `make deps` y después `make integration`.
10. Borra la instancia y su base de datos: `make instance-clean`.

## Publicación de versiones

1. Fija la versión nueva, por ejemplo `0.14.0`, en `appinfo/info.xml` y en `package.json`:

   ```bash
   sed -i 's|<version>[^<]*</version>|<version>0.14.0</version>|' appinfo/info.xml
   npm version 0.14.0 --no-git-tag-version
   ```

2. Regenera `openapi.json`, que copia la versión de `info.xml`, con la instancia levantada: `make openapi`.
3. Escribe en `NOVEDADES.md` la sección `## 0.14.0 - AAAA-MM-DD` con lo que nota una persona (sin ella, `release.yml` falla) y fusiona el cambio en `main` por pull request.
4. Crea la etiqueta sobre `main` y súbela:

   ```bash
   git switch main && git pull
   git tag v0.14.0
   git push origin v0.14.0
   ```

5. Aprueba la ejecución que espera en el entorno `release`. `.github/workflows/release.yml` comprueba que la etiqueta sea `v` más la versión de `info.xml`, firma `SHA256SUMS` y publica `farmacia.tar.gz`, `info.xml`, `SHA256SUMS` y `SHA256SUMS.minisig`.

## Documentación

- [Farmacia: diseño y contratos](https://aps-conecta.github.io/documentation/desarrollo/farmacia.html): la vía única de escritura, la API OCS, los estados de la importación, los errores, los invariantes y la deuda técnica.
- [Guía de uso de Farmacia](https://aps-conecta.github.io/documentation/usuario/farmacia.html): consultar la lista, retirar y restaurar, importar y exportar la planilla, mantener los vocabularios y la importación por occ.
- [Novedades de Farmacia](https://aps-conecta.github.io/documentation/proyecto/novedades/farmacia.html): los cambios visibles, por versión.

## Licencia

AGPL-3.0-or-later ([`LICENSE`](LICENSE)). Los componentes de terceros del paquete y sus licencias están en [`THIRD-PARTY-NOTICES.md`](THIRD-PARTY-NOTICES.md); los avisos de la organización, en el [aviso legal](https://aps-conecta.github.io/documentation/aviso.html).
