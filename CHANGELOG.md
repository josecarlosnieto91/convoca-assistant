## [0.2.36] — 2026-12-06

### Rendimiento

- **La indexación va por lotes (#65, #75).** Los cinco proveedores pedían `posts_per_page => -1`:
  con miles de artículos se llevaban la memoria por delante a mitad de la pasada. Ahora
  `ids_por_lotes()` pide 500 de cada vez, con tope de 20.000 por proveedor.
- **El grafo no hace una consulta por entrada (#47).** `get_relations()` lanzaba hasta dos
  `WP_Query` por entrada; con cien entradas y cinco proveedores eran mil consultas.
  `get_relations_bulk()` lee los términos de todas de una vez y empareja en memoria.
- **La exportación también va por lotes (#44).** `recorrer_posts()` es un generador: no hay que
  tener todas las FAQ y artículos en memoria para escribir el fichero.
- **El encadenado del grafo dejó de ser cuadrático (#45).** `array_merge()` dentro del bucle
  copiaba el array entero en cada tipo; ahora se vuelca por referencia.

### Corrección

- **La reconstrucción del índice usa un cerrojo de verdad (#40).** El `transient` no era atómico:
  dos peticiones simultáneas lo leían viejo y las dos reconstruían. Ahora `add_option()` —un
  INSERT sobre clave única— y `delete_option()` al terminar.
- **La importación tiene tope (#43).** Cinco megas de JSON pueden describir cientos de miles de
  FAQ; a partir de 5.000 elementos por lista se rechaza el fichero diciendo cuántos trae.

## [0.2.35] — 2026-12-06

### Privacidad y datos

- **El índice se construye como visitante anónimo (#73).** Al regenerar desde el panel, el usuario
  era el admin y `the_content`/`get_the_excerpt` aplicaban los filtros de membresía: contenido
  restringido acababa en un índice que sirve cualquiera. Ahora se indexa con
  `wp_set_current_user( 0 )` y se restaura el usuario al salir. El título pasa por
  `wp_strip_all_tags()`.
- **La descarga de la copia ya no se trunca (#41).** El `Content-Length` se calculaba sobre la
  codificación compacta y el cuerpo iba con sangrado: el navegador cortaba el fichero y el backup
  quedaba en un JSON inválido sin avisar. Una sola codificación para las dos cosas.

### Corrección

- **El recuento de entradas usa el mismo filtro que la indexación (#76).** `get_entry_count()` no
  aplicaba la exclusión por `_convoca_assistant_exclude`: el admin veía 349 donde había 340.
- **El precio de WooCommerce va sin HTML (#74).** `wc_price()` devuelve un `<span>`; ahora se
  guarda el texto limpio y el importe en `price_raw` para poder ordenar.
- **Una entrada sin `id` ya no rompe el grafo (#46).** `$entry['id']` faltante metía un `null` en
  las aristas; se descartan las entradas sin identificador y el tipo se valida. El recorrido del
  índice sale de `build()` a `aristas_por_tipo()` y compañía, que además dejan el método por
  debajo del umbral de complejidad.

## [0.2.34] — 2026-12-06

### Seguridad

- **Los ajustes numéricos tienen rango (#63).** Un `search_bm25_k1` de 10⁹ o un
  `search_max_results` a cero no dan error: dan resultados absurdos. Ahora cada número se acota
  (`Settings::RANGOS`) antes de guardarse.
- **Una clave desconocida ya no entra en los ajustes (#64).** El `default` guardaba `null` para
  cualquier campo que el panel no conoce; ahora se ignora. Y un campo de texto que llega como
  array (`widget_title[]`) ya no vacía el ajuste en silencio.
- **El límite de peticiones no se puede eludir con cabeceras (#62).** Detrás de Cloudflare se usa
  `CF-Connecting-IP` **solo** si la petición viene de un rango de Cloudflare; con proxy propio se
  toma el último salto de `X-Forwarded-For`, no el primero (que lo escribe el cliente). El TTL del
  contador ya no se renueva en cada acierto: era una ventana deslizante que no cerraba nunca.
- **El registro público acota lo que guarda (#61).** Consulta a 255 caracteres, URL a 500 y
  saneada, puntuación entre 0 y 1, tiempo máximo diez minutos, `response_id` sin negativos.

### Pruebas

316 pruebas. `SettingsTest` cubre los rangos, las claves desconocidas y los campos que llegan como
array; `RESTControllerTest` fija que el salto de confianza es el último.

## [0.2.33] — 2026-12-06

### Seguridad

- **La importación comprueba que el temporal es una subida real (#42).** Leer una ruta de
  `$_FILES` sin `is_uploaded_file()` es leer un fichero del servidor; y sin comprobar la forma del
  array, un POST con `import_file=texto` hacía que `$file['error']` fuese una letra y PHP 8
  avisara. La comprobación va tras las validaciones baratas (tamaño y extensión), para no tocar el
  disco si el archivo ya no vale.
- **El temporal del índice ya no tiene nombre predecible (#39).** Era `index.json.tmp.<pid>` en
  `uploads/`, un directorio que puede leer cualquiera: dejaba preparar un symlink antes de la
  escritura. Ahora lleva sufijo aleatorio y las escrituras se serializan con `flock` sobre
  `index.lock`.

### Pruebas

`is_uploaded_file()` no se puede sustituir con un doble (es nativa), así que la comprobación pasa
por el filtro `convoca_assistant_fichero_subido`: las pruebas lo fuerzan y el camino queda cubierto.

## [0.2.32] — 2026-12-06

### Corregido

- **«Sin respuesta» ya no devuelve menos filas de las pedidas (#60).** La consulta pide un margen
  (4× el límite, tope 500) y recorta después de descartar las que ya tienen respuesta; antes el
  `LIMIT` se aplicaba antes del filtro. El índice no se relee por fila: `Searcher` lo cachea por
  petición desde #59.

## [0.2.31] — 2026-11-28

### Corregido

- **el ajuste «Cliente / Servidor / Ambos» ya cambia el motor del widget**: `searchMode` llega al front; «Servidor» consulta `POST /assistant/search` y «Ambos» fusiona servidor y cliente sin duplicados.

## [0.2.30] — 2026-11-28

### Corregido

- **sin sesión PHP en consultas públicas**: el identificador anónimo se deriva de la petición y el día; el widget ya no abre una sesión por visita.
- **escritura atómica del índice**: se escribe a un temporal y se renombra; un lector nunca ve un JSON a medias.
- **una marca de sucio durante la reconstrucción no se pierde**: solo se limpia si la marca es la misma que al empezar.
- **el aviso del panel no recalcula 200 búsquedas en cada pantalla**: se cachea 5 minutos y se invalida al registrar una consulta.

## [0.2.29] — 2026-11-11

### Corregido

- **El índice público se sirve sin htaccess y se invalida al cambiar el dominio**
- Se elimina la regla Deny y home/siteurl marcan el índice como sucio.

## [0.2.28] — 2026-11-09

### Seguridad

- La sesión del asistente endurece su cookie antes de `session_start()`: `HttpOnly`, `Secure`
  cuando el sitio va por HTTPS y `SameSite=Lax`. Antes heredaba los valores de php.ini, que dejan
  el identificador de sesión legible por JavaScript y viajando en peticiones cruzadas.

## [0.2.27] — 2026-11-02

### Cambiado

- **suelo de PHP a 8.2**: Core lo exige desde 2.3.55 (la librería de QR que ahora comparte pide 8.2). Declararlo evita prometer una versión en la que el plugin no puede funcionar.

## [0.2.26] — 2026-11-01

### Corregido

- **dependencia declarada**: el plugin usa `Convoca\Core\Logger` y
  `Convoca\Core\Utils`, pero no declaraba `Requires Plugins: convoca-core`.
  Con Core desactivado, la ruta REST del asistente producía error fatal.

## [0.2.25] — 2026-11-01

### Cambiado

- **umbral del buscador a 0.35**

## [0.2.24] — 2026-10-31

### Cambiado

- **registro de consultas sin respuesta**

## [0.2.23] — 2026-10-26

### Cambiado

- **buscador, columnas y grafo**
- El buscador encuentra una pregunta natural sobre una entrada.
- La columna de fecha deja de inventarse cuando el listado no la tiene.
- El grafo tolera una relacion sin peso.

## [0.2.22] — 2026-10-21

### Cambiado

- **Cinco ficheros de prueba que no ejecutaba nadie pasan a la suite real.** Vivían en `tests/` como
  `test-*.php` con la clase base de WordPress y **no los invocaba ni el CI ni `composer`**: eran cobertura de
  mentira. Cuatro se han portado a `tests/Unit` (Indexer, Installer, Searcher) con `PHPUnit\Framework\TestCase`
  y lo que usaban de WordPress ya lo daban los dobles del bootstrap; sus comprobaciones pasan y suman 37 tests.
- **Ocho comprobaciones quedan retiradas y documentadas** (issue #18): no pasaban al ejecutarlas por primera
  vez, y no se sabe si el código cambió de comportamiento o la prueba se quedó atrás. Se sacan a la luz en el
  issue en vez de dejarlas ahí en verde falso: el Starter Pack (5 errores + 1 fallo), la estructura del grafo
  y el cálculo de la puntuación del buscador.
- **Fuera `wp-phpunit/wp-phpunit` y `yoast/phpunit-polyfills`**: solo existían para esas pruebas.

## [0.2.21] — 2026-10-16

### Arreglado
- **La FAQ del aparcabicis no se recuperaba con una consulta coloquial (issue #14).** Las consultas que
  se lanzan al motor son los tokens juntos, los bigramas y los trigramas: con «¿dónde dejo la bici?» se
  buscaba «donde dejo bici» y sus trozos, pero **nunca «bici»**, que es justo la palabra que la FAQ tiene
  en sus palabras clave. Fuse no casa un patrón de 19 caracteres con una palabra de 4. Ahora, además de
  las consultas de siempre, se **rescatan las entradas cuya palabra clave contiene el token tal cual**.
  Es quirúrgico y no un segundo barrido: lanzar los tokens sueltos al motor arreglaba el caso pero metía
  tanto candidato que la recall@3 del arnés de calidad caía 3 puntos; con el rescate por palabra clave,
  el arnés queda **idéntico** (78,8 / 90,9 / 0,858 / 0,883 servidor · 78,8 / 87,9 / 0,849 / 0,879
  cliente, medido con y sin el cambio).

### Pruebas
- La batería de la demo lleva ahora la aserción del caso: «¿dónde dejo la bici?» tiene que devolver
  **3019** en primer lugar.

## [0.2.20] — 2026-10-16

### Arreglado
- **«Sin respuesta» daba por contestada cualquier consulta** (convoca-assistant#13), así que la pantalla se
  quedaba vacía y no podía volver a llenarse: el criterio llamaba a la búsqueda **sin umbral**, mientras la
  búsqueda del sitio —y el widget— descartan por debajo del suyo. En la demo, una consulta que puntuaba 0,1033
  con el umbral del sitio en 0,15 aparecía como resuelta cuando estaba registrada como `response_found = 0`.
  Ahora el umbral vive en `Searcher::umbral_configurado()` —**una sola fuente**— y lo usan la pantalla y la
  búsqueda por REST: es exactamente el umbral con el que la búsqueda decidió que no había respuesta, así que la
  pantalla no puede contradecir a su propio registro.

### Notas
- Dos pruebas nuevas del umbral (el del sitio, y el de fábrica cuando no hay ninguno configurado). Total: 36.
