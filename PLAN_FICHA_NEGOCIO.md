# Plan · Ficha interpretativa para personas de negocio

**Estado:** propuesta en implementación. Queda pendiente del **visto** del usuario antes de considerarla cerrada.

## 1. Problema que resuelve

La ficha actual está escrita para quien construyó el modelo: muestra índices, percentiles, afinidades, descuentos y bonificaciones. Una persona de negocios ve números grandes y se retira antes de leer la recomendación.

La nueva ficha debe responder, en este orden:

1. ¿Qué lugar es y dónde está?
2. ¿Conviene o no para mi rubro?
3. ¿Por qué?
4. ¿Qué hago ahora?
5. ¿Cuáles son los cinco puntos que el panel ya destaca en ese distrito?
6. ¿De dónde salen los datos? (en lenguaje comprensible y con trazabilidad)

## 2. Principios

- **Texto primero, número después.** El cuerpo principal no muestra índices, decimales ni fórmulas.
- **El ranking manda.** Los cinco puntos críticos son los mismos cinco que calcula hoy el panel (`Top 5`), no un ranking nuevo.
- **Nombres reales.** Cada punto se identifica con el lugar con nombre más cercano (colegio, universidad, centro de salud, parque, etc.) y con la vía de referencia.
- **Sin números grandes.** Las distancias se dicen con palabras («a pocos pasos», «a una cuadra»). El identificador técnico queda en una línea pequeña al pie, para auditoría.
- **Fuente visible.** La última sección cita INEI, MINEDU/ESCALE, RENIPRESS, OpenStreetMap y OGIT con su licencia. La explicación de los cálculos queda en la API, no en el relato principal.
- **Honestidad.** La demanda escolar es población cautiva en horario escolar, no residentes ni flujo peatonal. Urbania sigue siendo demostrativo y no se usa para decidir.

## 3. Mapa de número → lenguaje de negocio

| Dato interno | Texto que ve el usuario |
| --- | --- |
| `ioc_<rubro>` alto / medio / bajo | «Muy favorable», «favorable», «equilibrada», «con cautela», «poco favorable» |
| `demanda` (alumnos a 300 m) | «Hay alumnos y docentes cerca en horario escolar» / «Demanda escolar moderada» / «Poca demanda escolar cercana» |
| `accesibilidad` (anclas a 500 m) | «Bien conectado», «Entorno con servicios», «Pocas referencias cercanas» |
| `sat_<rubro>` y locales activos | «Poca competencia», «Oferta moderada», «Rubro ya muy atendido» |
| `uso_comercio` | «Comercio permitido», «Permitido con condiciones», «Zona sin comercio permitido» |
| Distancia en metros | «A pocos pasos», «a una cuadra», «a dos cuadras», «en el entorno cercano» |
| Fórmula `ioc_base` / ajustes | No se muestra en el relato; se conserva en `metodo` de la API para auditoría |

## 4. Datos que se usarán y fuente

| Dato | Origen | Para qué sirve en el relato |
| --- | --- | --- |
| Manzana, distrito, estrato, población | INEI / estratos (vía `manzana`) | Saber en qué zona estamos, sin exponer el estrato como cifra central |
| Nombre de referencia | `minedu_local` (MINEDU / ESCALE) y `ancla` (RENIPRESS / OpenStreetMap) | Dar nombre real al punto seleccionado y a los cinco críticos |
| Vía cercana | `via` (Sistema Vial Metropolitano / OpenStreetMap) | Ubicar «junto a Avenida…», «cerca de la calle…» |
| Demanda cautiva | `minedu_local` a 300 m (MINEDU / ESCALE) | Explicar por qué hay movimiento en horario escolar |
| Accesibilidad | `ancla` a 500 m (RENIPRESS / OpenStreetMap) | Explicar por qué es fácil o difícil llegar |
| Competencia | `empresa.activa = 1` (registro comercial de la app) | Avisar si el rubro ya está muy atendido |
| Permisos | `uso_zona` / `uso_comercio` (OGIT / Municipalidad de Lima) | Avisar si hace falta revisar el uso permitido |
| Precios / alquileres | Urbania (demostrativo) | **No se usa** para recomendar; se menciona solo como límite |

## 5. Estructura nueva de la ficha

1. **Veredicto.** Un titular y un párrafo. Sin cifras.
2. **Dónde está.** Nombre del lugar, vía de referencia, distrito y Posición dentro del distrito. Identificador técnico en letra pequeña.
3. **Por qué conviene (o por qué no).** Cuatro tarjetas: demanda, accesibilidad, competencia y permisos.
4. **Qué conviene hacer.** Recomendación concreta + qué vigilar.
5. **Puntos críticos del distrito.** Los cinco del `Top 5`, con puesto por orden, nombre, ubicación y motivo. El punto seleccionado se resalta si está en la lista.
6. **De dónde salen los datos.** Tabla de procedencia con cinco columnas, adaptada al lenguaje del negocio y sin recortarse en A4.

## 6. Diseño

Paleta GeoMetropolitano: grafito `#2C313F`, acento rojo `#E43540`, superficie `#FFFFFF`, texto secundario `#6B7684`, líneas `#E4E7EC`.

- Cabecera con degradado grafito → rojo y título narrative.
- Insignia de veredicto con color por tono (favorable / equilibrado / cautela).
- Tarjetas de señales con borde superior de color y texto corto.
- Ranking en tarjetas numeradas por orden, con el punto seleccionado marcado en rojo.
- Misma plantilla para modal, `ficha.html` y PDF (`@media print`, `printBackground`).

## 7. Verificación

- La API conserva todos los campos numéricos antiguos (auditoría) y añade `lugar`, `puntos_criticos` y `relato`.
- `api-check`: valida nombres, cinco puntos, motivos en español y que el ranking coincida con el panel.
- `verify`: valida que el modal y la página muestren seis secciones, cinco puntos críticos y texto interpretativo.
- `reporte_pdf.mjs` + `f7`: validan que el PDF no recorte la tabla de procedencia y que el relato principal no contenga decimales, fórmulas ni «/100».

## 8. Entrega

- Generar PDF de ejemplo y captura de la página.
- Preparar commit candidato y publicarlo.
- **Esperar el visto del usuario.** Si pide ajustes, se aplican sobre este mismo plan.
