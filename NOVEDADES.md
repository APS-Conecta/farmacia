<!-- SPDX-FileCopyrightText: 2026 APS Conecta -->
<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
# Novedades de Farmacia

## 0.17.3 - 2026-12-26

- La aplicación empieza con el indicador de carga de Nextcloud. Si no ha empezado en 20 segundos, una línea dice que no se pudo cargar y qué hacer.
- «Guardar» y «Guardar fila» conservan su nombre mientras se guarda y muestran un indicador pequeño.
- En el formulario de un medicamento, los campos ya no se salen del panel cuando la categoría terapéutica es larga.
- Si retiras, restauras o marcas un medicamento «Sin disponibilidad» mientras se aplica una planilla, la respuesta muestra lo que quedó guardado.

## 0.17.2 - 2026-12-26

- En la ficha de un medicamento, cada valor aparece junto a su propia etiqueta en cualquier ancho de pantalla. Antes «Ajuste renal» podía quedar al lado del valor de «Lactancia».
- Las hojas impresas llevan arriba el nombre del establecimiento, si el servidor lo tiene configurado. Si no, llevan el nombre del servidor, como antes.
- Si editas un medicamento desde un script mientras se aplica o se deshace una planilla, se guarda todo lo que enviaste y la respuesta muestra lo que quedó guardado.

## 0.17.1 - 2026-12-25

- «Guardar» ya no pisa el cambio de otra persona: si el medicamento cambió después de abrir el formulario, no se guarda nada, el formulario lo dice y conserva lo que escribiste.
- Una edición guardada mientras se aplica o se deshace una planilla ya no se pierde. Si la planilla retira ese medicamento, la edición se rechaza.
- «Deshacer» un lote respeta un medicamento que alguien editó en el mismo segundo en que se aplicó. En los lotes aplicados antes de esta versión, una edición anterior a la actualización todavía se reconoce por su hora.
- «Actualizado el … por …» nombra siempre a quien guardó el último cambio, también si tuvo que esperar a que terminara una importación.
- Los nombres largos de categorías, niveles de lactancia y canales de abastece se leen completos.
- Si consultas la lista desde un script, `?search=` busca `%`, `_` y `?` tal como los escribes, y responde 400 a un texto que no es UTF-8.

## 0.17.0 - 2026-12-24

- Antes de actualizar: la etiqueta de auditoría en `nextcloud.log` pasa de `HIPAA_AUDIT` a `FARMACIA_AUDIT`. Una búsqueda o una alerta debe buscar las dos.
- Antes de actualizar: si dejaste abierta una revisión de importación en el navegador, recarga la página. Sin recargar, «Aplicar» no aplica nada si el lote cambia o restaura un medicamento. Después abre el lote desde «Lotes recientes» y márcalo de nuevo.
- Antes de actualizar, si aplicas lotes con un script: `POST /import/{id}/apply` no aplica nada cuando el lote cambia o restaura un medicamento y `marks` no devuelve el `mark` que la revisión entregó con esa fila. `occ farmacia:import --apply` no lo necesita.
- «Aplicar» ya no sobrescribe un medicamento de «Cambian» que alguien editó después de la revisión: no aplica nada, dice cuál es y vuelve a mostrar su antes → después.
- Cada fila de «Están retirados» muestra lo que «Restaurar» cambiaría, o dice que no cambia nada. «Aplicar» tampoco sobrescribe un medicamento marcado que cambió después de la revisión.
- Un formulario abierto cuando se aplica o se deshace un lote toma los valores guardados en los campos que no editaste, así «Guardar» no revierte la importación. Si la lista no se puede volver a leer y cancelas la recarga, la aplicación te pide recargar la página.

## 0.16.0 - 2026-12-23

- Antes de actualizar: la actualización cambia la base de datos. Agrega los niveles de lactancia («Evitar», «Precaución» y «Compatible») y las notas. Cada medicamento existente muestra «Lactancia» como «Sin dato» hasta que farmacia lo complete.
- Antes de actualizar: aplicar un lote ya no espera que se resuelvan todos los problemas. Las filas con problemas quedan fuera y las demás entran, en la pantalla y con `occ farmacia:import --apply`.
- Cada medicamento admite un nivel de lactancia y una nota, y una nota de embarazo. La lista gana la columna y el filtro «Lactancia», y farmacia mantiene los niveles en «Niveles de lactancia».
- Importar es una página: muestra lo que cambia, permite corregir una fila en el momento y marcar qué retirar o restaurar, y «Deshacer» también revierte esas marcas. La revisión avisa de un medicamento repetido.
- La planilla se importa y se exporta en Excel o CSV, con una plantilla vacía para descargar y las columnas «Embarazo nota», «Lactancia» y «Lactancia nota».
- «Imprimir», para cualquier cuenta, muestra las hojas e imprime lo filtrado como tabla completa, tarjetas o fichas completas, en Carta u Oficio.
- El menú izquierdo ya no tapa el aviso de retiro: puedes presionar «Deshacer» y «Cerrar».
- Límites de un Excel: se lee solo la primera hoja, una celda con error (#VALUE!, #REF!…) cuenta como vacía y un valor de «Mg» como «3.125» queda por confirmar.

## 0.15.0 - 2026-12-23

- Antes de actualizar: solo pueden editar y exportar quienes tienen el cargo «Jefe/a de Farmacia» o «Químico/a Farmacéutico/a» (los grupos `role-jefe-farmacia` y `role-quimico-farmaceutico`), y los administradores. Agrega a uno de esos grupos a quienes mantienen la lista. Las demás cuentas, TENS de Farmacia incluidos, leen.
- Antes de actualizar: los medicamentos existentes muestran «falta la unidad» hasta que farmacia la complete en «Falta la unidad». No se supone ni se convierte ningún valor.
- La lista de medicamentos se lee en una tabla o en tarjetas, con filtros desplegables en una franja superior, y una ficha de solo lectura con la seguridad primero.
- El menú izquierdo es de quien edita: agregar, importar, exportar, «Por completar» y «Configuración», con páginas para trazadores, categorías y canales de abastece.
- La concentración lleva su unidad, que también viaja en la columna «Unidad» de la planilla. La presentación sugiere las formas farmacéuticas del ISP, y el formulario avisa de un medicamento repetido.
- «Sin disponibilidad» marca un medicamento con su fecha, y la ficha dice quién lo cambió por última vez.
- La búsqueda también encuentra por código, indicación y programa, y los medicamentos retirados aparecen en la búsqueda de quien edita.

## 0.14.2 - 2026-12-19

Sin cambios visibles.

## 0.14.1 - 2026-12-19

- Los textos de la aplicación te tratan de «tú».
- Mientras se guarda, se retira o se restaura un medicamento, sus campos quedan bloqueados, así no pierdes lo que escribes en ese momento.
- Un medicamento nuevo ya no aparece con el GES o la restricción que habías dejado escritos en otro sin guardar.
- Después de aplicar o deshacer un lote se conservan la vista, la búsqueda y «Ver retirados», y la página no se recarga mientras tienes un medicamento abierto.
- Un lote que acabas de deshacer ya no vuelve a ofrecer «Deshacer».
- Un lote ya no queda bloqueado cuando alguien retira uno de sus medicamentos después de cargar la planilla.
- En la planilla, una celda de «Trazador» o «Riesgo colinérgico AM» que no dice sí ni no, como «?» o «-», queda marcada en la revisión. Antes se guardaba como «No».
- Una planilla con dos columnas para el mismo dato, como «Fármaco» y «Fármaco (DCI)», se rechaza y dice cuáles son. Antes valía la última, aunque estuviera vacía.
- Una celda con más de 200 valores queda marcada en la revisión, en vez de impedir que se aplique el lote completo.
- Dos personas que cambian categorías o canales de abastece al mismo tiempo ya no dejan dos con el mismo nombre.
- `occ farmacia:import` rechaza un `--actor` en blanco.

## 0.14.0 - 2026-12-08

- El ícono de la aplicación es nuevo.

## 0.13.1 - 2026-11-15

Sin cambios visibles.

## 0.13.0 - 2026-11-01

- Los cambios en los medicamentos, y las importaciones que se aplican o se deshacen, dejan una línea de auditoría en `nextcloud.log`.
- Al deshacer un lote, la ventana sigue abierta y dice cuántos medicamentos volvieron a su estado anterior y cuántos quedaron como estaban.
- Una línea de la planilla más corta que su encabezado ya no borra los datos de las columnas que no trae.
- En una planilla sin columna «Producto», las filas con un código nuevo quedan fuera y las demás se aplican. Antes no se aplicaba nada.
- Una celda «Código» demasiado larga queda marcada en la revisión, en vez de impedir la carga de la planilla.
- «Revisar» carga siempre la planilla que tienes elegida. Antes podía repetir la anterior.
- «Solo filas que esperan una decisión» ya no deja la lista vacía cuando decides la última.
- Un número GES demasiado grande se rechaza con un mensaje que lo explica.
- Una categoría o un canal de abastece no puede tomar el nombre de otro que ya existe.
- Al volver a la ventana de Farmacia se conservan la vista, la búsqueda y «Ver retirados».

## 0.12.0 - 2026-10-24

- Las listas de GES y de restricciones de un medicamento agregan el valor que escribes al presionar Enter.
- El campo para agregar una categoría o un canal de abastece queda vacío una vez guardado.
- La indicación del diálogo de exportación explica que la planilla es la lista de medicamentos que muestra la aplicación.
