# Atajos de verificación. Los targets se llaman como espera cualquier
# herramienta (test, lint): es el comando único del repo, sin recordar las
# opciones de composer.
.PHONY: test test-bench lint

# Estándar de código, análisis estático y pruebas, en ese orden.
test:
	composer test

# El arnés de calidad del buscador, con su informe en pantalla.
#
# `make test` deja el informe callado porque son más de cien líneas de tablas: enterraban los fallos de
# las demás pruebas. Aquí se pide a propósito.
test-bench:
	CONVOCA_BENCH_VERBOSE=1 vendor/bin/phpunit --filter SearchQualityTest

# Solo el estándar de código.
lint:
	composer phpcs
