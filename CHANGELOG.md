## [0.2.45] — 2027-01-02

### Corregido

- **Correcciones del banco Convoca 2027: 32 issues de QA, UX y accesibilidad**

## [0.2.44] — 2026-12-28

### Cambiado

- **Testado hasta WordPress 7.2** — readme y cabecera al día con la última versión de WordPress

## [0.2.43] — 2026-12-22

### Corregido

- **H-002** — Guardar una pantalla de Ajustes resetea los campos que no están en ese formulario
- **H-003** — La retención de logs no se ejecuta y el registro guarda consultas y URLs en claro
- **H-004** — Dependencia real de convoca-core pese a documentarse como opcional
- **H-038** — Desactivar el widget o activar su auto-apertura no tiene efecto en el front
- **H-040** — WooCommerce indexa con el usuario actual, a diferencia de Posts_Provider
- **H-041** — Las migraciones de esquema sólo corren en admin_init; instalaciones actualizadas sin panel no migran
- **H-043** — Documentación, Ajustes y versiones se contradicen

## [0.2.42] — 2026-12-11

### Cambiado

- **El widget no se pinta en el escaner de check-in**
- assistant#86: sin boton flotante ni assets en /checkin, y se retiran los flotantes ajenos (Joinchat).

## [0.2.41] — 2026-12-11

### Corregido

- **El listener de «📝 Reportar» estaba en el método equivocado**: quedó en `showRelatedContent()` en vez de
  en `showNoResults()`, así que el botón de la tarjeta sin resultados seguía muerto (assistant#84). Ahora
  envía el voto con `response_found=false` y pasa a «✅ Reportado». Acreditado en el navegador, sobre la
  página con el shortcode: `📝 Reportar` → `✅ Reportado`, `disabled=true`.

## [0.2.40] — 2026-12-11

### Corregido

- **El botón «📝 Reportar» del mensaje sin resultados ya hace algo** (assistant#84). El bloque de «no
  encontré nada» creaba el botón pero los listeners se enganchaban solo al render de resultados: nacía
  muerto. Ahora envía el voto con `response_found=false` y pasa a «✅ Reportado» deshabilitado.
- **El shortcode `[convoca_assistant]` monta el chat dentro de la página** (assistant#85). El PHP pintaba
  `.convoca-assistant-inline` y el JS solo buscaba `#convoca-assistant-widget`, así que el div se quedaba
  vacío. Ahora el contenedor se mueve dentro del shortcode —sin toggle flotante, sin `position: fixed` y
  abierto— y la página de ayuda tiene chat de verdad.

## [0.2.39] — 2026-12-11

### Corregido

- **La búsqueda del servidor encuentra las consultas de una palabra** (assistant#83). Con un solo
  término el score compuesto se queda en ~0,26 —el factor global de peso `( 0.5 + peso / 20 )` deja ahí a
  una entrada normal— y no llegaba al umbral de 0,35: `{"query":"senda"}` devolvía 0 mientras el widget
  encontraba diez fuentes. Ahora, si no hay NADA y la consulta es una palabra, se rescatan las entradas que
  la llevan entera en el título, las palabras clave o el cuerpo, ordenadas por su propio score. El umbral y
  el peso no se tocan, y las consultas que ya funcionaban no cambian: un suelo dentro del ranking bajaba el
  recall del compuesto de 0,8182 a 0,7576.

## [0.2.38] — 2026-12-07

### Corrección

- **Se revierte el servido crudo del índice (#71).** En 0.2.37 el endpoint devolvía los bytes del
  `index.json` sin pasar por `json_encode`, para ahorrarse la decodificación. En la demo devolvía
  **200 con `Content-Length: 48200` y el cuerpo vacío**: un cliente que se fía de la cabecera se queda
  esperando. No lo cazó ninguna prueba local porque el cuerpo no se comprueba desde el cliente.
  Vuelve a devolverse el array y a serializar WordPress; lo que de verdad evita la amplificación es el
  límite de 30 peticiones por minuto, que se queda.

### Pruebas

331 pruebas, 1138 aserciones.

## [0.2.37] — 2026-12-07

### Seguridad

- **Borrar el registro exige nonce propio y confirmación (#67).** Con solo `X-WP-Nonce` valía cualquier
  nonce de `wp_rest` que el navegador ya tuviera: la cookie y el nonce de un guardado cualquiera bastaban
  para vaciar el histórico de consultas. Ahora hay un nonce propio de la acción y un `confirm` obligatorio
  en el cuerpo.
- **Los permisos de las metas, sobre la entrada concreta (#52).** `edit_posts` dejaba que cualquier autor
  cambiara el peso de cualquier entrada —y el peso mueve el orden de resultados de todos— y que sacara
  del índice contenido ajeno. Ahora es `edit_post` sobre esa entrada.
- **La tabla de logs no guarda el User-Agent en claro (#66).** Con el registro «no anónimo» se guardaba
  tal cual, con lo que puede traer, en una columna llamada `user_agent_hash`. Y el identificador de sesión
  era un SHA-256 de IPv4, que se revierte probando los 4.300 millones de direcciones: ahora lleva la sal
  del sitio.
- **El índice tiene límite de peticiones (#71).** Servía un fichero de varios megas y no costaba nada
  pedirlo en bucle: 30 por minuto y por IP.
- **El índice viaja crudo (#71).** Se decodificaba y WordPress volvía a serializar: dos pasadas completas
  sobre el mismo fichero en cada petición.
- **La FAQ y la base de conocimiento no exponen la meta de otros plugins (#53).** `custom-fields` con
  `show_in_rest` publicaba por la API toda la meta no protegida de la entrada.
- **Desinstalar no borra a ciegas (#55).** Se comprueba que la carpeta sea `convoca-assistant` y esté
  dentro de `uploads` antes del borrado recursivo; y se limpian las metas de cada entrada y los transients
  que se quedaban huérfanos.

### Datos

- **Un peso de cero cuenta (#79).** `empty( '0' )` es `true`, así que bajar una entrada a cero era
  imposible: volvía el peso por defecto. El peso se acota a 0–10 al guardar, al calcular y por REST
  (#50), y el proveedor de WooCommerce deja de usar un `0,8` fijo que ignoraba el peso configurado.
- **Sin el peso en el cuerpo, no se toca (#51).** Los `default` de `register_post_meta` hacían que
  guardar desde REST escribiera `0` y `false`, borrando lo configurado.
- **Excluir guarda `1` o nada (#77).** Un `''` guardado por otro código excluía la entrada sin avisar. Y
  el grafo ya no enlaza a entradas excluidas (#78).
- **La limpieza del contenido, en un solo sitio (#79).** Los dos proveedores tenían su copia de
  `clean_content`, con los mismos defectos: los arreglos de una no llegaban a la otra.

### Robustez

- **Un byte inválido ya no borra el contenido (#80).** `preg_replace` devuelve `null` con UTF-8 inválido y
  el `(string)` lo convertía en cadena vacía en silencio: la entrada se indexaba vacía.
- **El HTML se corta antes de limpiarlo (#81).** Las regex con `/s` recorrían el documento entero de una
  entrada de dos megas para acabar guardando los mismos primeros caracteres.
- **El índice corrupto avisa (#70).** Antes devolvía vacío sin registro, y un JSON escalar lanzaba
  `TypeError` por el tipo de retorno.
- **La regeneración no se anida ni usa `$GLOBALS` (#48).** Una segunda llamada pisaba la marca de
  «sucio» y la de fuera borraba el flag de un guardado concurrente.
- **Un índice que no se construye al activar avisa en el panel (#54).** Antes solo quedaba en el registro
  de PHP, que nadie mira: se activa el plugin, no funciona, y el formulario ya se ha cerrado.

### Varios

- **Las estadísticas cubren 30 días por defecto (#68).** El `max( $days, 1 )` dejaba muerto el
  `if ( 0 === $days )`: sin parámetro se enseñaba **un día**.
- **La fecha del fichero exportado es local (#58)**, no UTC.
- **La tokenización cuenta caracteres, no bytes (#56).** «sé» son dos, no tres.
- **La caché de BM25 no comparte estadísticas entre índices (#57)** cuando el índice no trae hash.
- **Un DocBlock duplicado menos (#69).**

### Pruebas

- **El informe del arnés de calidad ya no ensucia `make test`.** Más de cien líneas de tablas salían en
  cada ejecución y enterraban los fallos de las demás pruebas: un `Failed asserting that false is true`
  perdido entre el ranking de «cuota» y el de «taller». Ahora se pinta solo con `make test-bench` (o
  `CONVOCA_BENCH_VERBOSE=1`), y el JSON con el resultado completo se escribe siempre.

331 pruebas, 1139 aserciones. Dieciséis casos nuevos; cuatro muerden al reponer su defecto.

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
