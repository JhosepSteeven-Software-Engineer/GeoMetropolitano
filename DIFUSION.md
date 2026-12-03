# GeoMetropolitano — contexto y kit de difusión

Documento de trabajo para afiches, anuncios y presentaciones.
Cifras verificadas contra la base local el 2026-12-01.

---

## 1. Contexto del proyecto

### 1.1 En una frase

**GeoMetropolitano convierte 92.652 manzanas de Lima Metropolitana en una decisión comercial que se puede leer, cuestionar y auditar.**

No es un mapa de calor. Es una cadena de explicación:

**dato → señal → lectura → recomendación → fuente.**

### 1.2 El problema que ataca

Quien abre un negocio en Lima decide, casi siempre, con tres cosas frágiles:

- una corazonada sobre la calle;
- un mapa que muestra puntos pero no explica qué significan;
- un informe que nadie puede reconstruir ni discutir.

El resultado es una decisión difícil de defender: no se sabe qué se miró, qué se dejó fuera, ni cuánto pesa cada señal. GeoMetropolitano existe para cerrar esa brecha: **cada recomendación tiene que poder explicarse y cada dato tiene que poder rastrearse.**

### 1.3 La tesis (lo que hay que comunicar)

> El valor no está en el mapa. Está en la explicación que el mapa permite construir.

El proyecto no promete “el mejor local”. Entrega algo más útil y más honesto:

- un **veredicto** en lenguaje de negocio;
- las **señales** que lo sostienen;
- una **acción** concreta;
- los **riesgos** que hay que vigilar;
- la **procedencia** de cada dato;
- y un **contexto relativo** dentro del distrito.

Eso es lo que se ve en la ficha interpretativa: seis secciones, sin índices ni decimales en el relato principal. Las fórmulas y los puntajes viven en el payload de auditoría para quien quiera verificarlos.

### 1.4 Escala de datos

| Dimensión | Cifra | Fuente |
|---|---:|---|
| Distritos de Lima Metropolitana | 43 | límite distrital |
| Manzanas analizadas | 92.652 | cartografía base |
| Manzanas con puntaje | 92.652 | modelo propio |
| Locales comerciales activos | 17.967 | directorio de empresas |
| Locales educativos activos | 10.007 | MINEDU / ESCALE |
| Anclas de salud | 5.412 | RENIPRESS (SUSALUD/MINSA) |
| Anclas de proximidad OSM | 46.326 | OpenStreetMap |
| Anclas urbanas totales | 53.757 | integración de fuentes |
| Polígonos de zonificación | 108.602 | OGIT / MML, vigente 03-2026 |
| Manzanas con zonificación declarada | 89.189 (96,3 %) | cruce espacial |
| Rubros evaluados | 6 | configuración del modelo |

### 1.5 Cómo decide, explicado sin fórmula

El modelo mira cuatro cosas del territorio:

1. **Mercado** — cuánta actividad comercial hay alrededor.
2. **NSE** — el perfil socioeconómico de la zona.
3. **Ecosistema** — qué servicios y anclas urbanas generan llegada y permanencia.
4. **Accesibilidad** — qué tan conectado está el punto con vías y referencias.

Con eso arma una base. Después aplica dos correcciones por rubro:

- **penaliza la saturación**: si ya hay mucha oferta del mismo rubro, el puntaje baja;
- **premia la afinidad con la demanda**: si el rubro calza con la población cautiva cercana, el puntaje sube.

El resultado se acota entre 0 y 100. Cada rubro tiene su propia lectura: la saturación de gastronomía se mide a 600 m; otros rubros usan 500, 800 o 1.200 m.

Fórmula exacta, para auditoría:

```text
ioc_base = 0,35·Mercado + 0,25·NSE + 0,20·Ecosistema + 0,20·Accesibilidad
ioc_r    = clamp(0..100, ioc_base − 30·sat_r + 12·afin_r·dem/100)
```

**Lo que el índice no es:** una probabilidad de éxito, una proyección de ventas ni una tasación. Es una medida relativa de oportunidad territorial.

### 1.6 La ficha interpretativa (6 secciones)

Es la pieza central del producto y el mejor argumento de difusión.

1. **Veredicto** — qué tan buena es la oportunidad para el rubro, en una frase.
2. **Dónde está el punto** — distrito, vía de referencia y lugar con nombre real.
3. **Por qué conviene (o por qué no)** — demanda escolar, accesibilidad, competencia y uso de suelo, cada señal con su lectura.
4. **Qué conviene hacer ahora** — recomendación concreta y lista de riesgos a vigilar.
5. **Puntos críticos del distrito** — los cinco puntos que el panel ya destaca, con el seleccionado marcado.
6. **De dónde salen los datos** — tabla de procedencia: campo, qué mide, fuente, organización y licencia.

Detalles que sostienen la credibilidad:

- el **Top 5 es relativo al distrito**, no “las cinco mejores de Lima”;
- **confianza baja** significa que la manzana no tiene censo, no que la oportunidad sea mala;
- **oportunidad baja** mide saturación del entorno, no ausencia de demanda;
- la **demanda MINEDU** es población cautiva en horario escolar, no residentes ni flujo peatonal;
- la **competencia** cuenta solo locales activos;
- los **precios y alquileres** de referencia son demostrativos y no se usan para recomendar.

### 1.7 Casos de uso

- **Emprendedor**: comparar dos o tres manzanas antes de firmar un alquiler.
- **Franquicia**: priorizar expansión por distrito con un criterio común.
- **Municipio o aceleradora**: leer dónde falta oferta y dónde ya está saturada.
- **Docencia**: enseñar datos territoriales con un caso real, trazable y reproducible.
- **Evaluación preliminar de inmuebles**: descartar o priorizar puntos antes de la visita.

### 1.8 Límites honestos (decirlos también vende)

- El índice es **relativo**, no una garantía.
- La demanda escolar no representa a toda la población.
- La cobertura de OpenStreetMap es desigual entre zonas.
- La zonificación orienta; **la confirmación final es municipal**.
- Los precios son demostrativos.
- La competencia debe leerse en dos escalas: **dentro de la manzana y en el entorno**. Un punto con poca oferta interna puede estar rodeado de oferta a pocas cuadras.

---

## 2. Concepto creativo para la imagen

**“El mapa que se explica.”**

Un plano de Lima dibujado con precisión técnica, en el que un solo punto rojo no se queda en el mapa: se convierte en seis tarjetas de informe. La línea que une el punto con las tarjetas es el argumento visual del proyecto: **trazabilidad**.

La imagen debe sentirse como una pieza de consultoría editorial, no como un anuncio de tecnología. Mucho blanco, línea fina, un solo acento rojo, tipografía nítida.

### 2.1 Prompt principal (español)

```text
Afiche editorial vertical 4:5, fondo blanco papel mate (#FFFFFF) con textura de papel muy sutil. Composición de diseño de información suizo: precisa, luminosa, con mucho aire y márgenes generosos.

Mitad superior: la red vial y las manzanas de Lima Metropolitana dibujadas con líneas finísimas color grafito (#2C313F) sobre blanco, como un plano técnico elegante. Densidad media, trazos limpios, sin etiquetas ilegibles ni texto inventado. En el centro del mapa, un único punto rojo (#E43540), pequeño y nítido, con un halo circular delgado.

Desde ese punto salen seis líneas guía rojas muy delgadas que se ordenan hacia la mitad inferior y el costado derecho, donde se despliegan seis tarjetas rectangulares blancas con borde hairline (#E4E7EC), esquinas levemente redondeadas y sombra casi imperceptible. Cada tarjeta lleva: un número grande y fino en grafito (01, 02, 03, 04, 05, 06), un pictograma lineal mínimo en rojo (veredicto, pin de ubicación, barras de señal, flecha de acción, lista, tabla de fuente) y dos o tres barras finas grises (#6B7684) que sugieren texto sin formar palabras. La sexta tarjeta muestra una pequeña tabla de procedencia con puntos y líneas.

Una fina línea roja conecta el punto del mapa con la primera tarjeta, como un hilo de trazabilidad. En la esquina inferior izquierda, el texto "GeoMetropolitano" en grafito, tipografía sans serif geométrica, y debajo "Lima Metropolitana" en gris pequeño.

Estilo: cartel de consultoría de datos, editorial, sobrio, premium, plano, luminoso. Sin degradados, sin 3D, sin brillos, sin ruido. El rojo se usa solo en el punto, las guías y los pictogramas. La idea visual: un mapa que se convierte en una explicación legible. Todo el texto debe ser mínimo y nítido.
```

### 2.2 Prompt principal (inglés)

```text
Vertical editorial poster, 4:5, matte white paper background (#FFFFFF) with a very subtle paper texture. Swiss information-design composition: precise, luminous, generous white space and margins.

Top half: the street grid and city blocks of Lima drawn in ultra-thin graphite lines (#2C313F) on white, like an elegant technical plan. Medium density, clean strokes, no illegible labels, no invented text. At the center of the map, a single small, crisp red dot (#E43540) with a thin circular halo.

Six very thin red leader lines radiate from that dot toward the lower half and right side, where six white rectangular cards unfold, each with a hairline border (#E4E7EC), slightly rounded corners and a barely visible shadow. Each card has a large thin graphite number (01, 02, 03, 04, 05, 06), a minimal red line icon (verdict, location pin, signal bars, action arrow, list, source table) and two or three thin gray bars (#6B7684) suggesting text without forming words. The sixth card shows a small provenance table made of dots and lines.

A thin red line connects the map dot to the first card, like a thread of traceability. Bottom-left: the word "GeoMetropolitano" in graphite geometric sans-serif, and below it "Lima Metropolitana" in small gray type.

Style: data-consultancy poster, editorial, restrained, premium, flat, luminous. No gradients, no 3D, no gloss, no noise. Red only on the dot, the leader lines and the icons. Visual idea: a map that turns into a readable explanation. All text must be minimal and razor-sharp.
```

### 2.3 Variantes

**B — “Seis capas de una decisión” (para explicar el modelo)**

```text
Composición isométrica editorial sobre fondo blanco: seis capas finas y translúcidas apiladas como hojas de papel, cada una con un patrón territorial distinto dibujado en línea grafito (#2C313F): manzanas, puntos de demanda, locales de competencia, conexiones de accesibilidad, polígonos de zonificación y, arriba, una tarjeta de recomendación. Un solo punto rojo (#E43540) atraviesa las capas con una línea vertical delgada. Luz de estudio suave, sombras mínimas, estética de plano arquitectónico. Sin texto ilegible, solo números 01–06.
```

**C — “La manzana que habla” (para redes)**

```text
Primer plano editorial de una sola manzana urbana de Lima dibujada con líneas finísimas grafito (#2C313F) sobre blanco. En el centro, un pin rojo (#E43540) minimalista. Alrededor, seis etiquetas de anotación rectangulares blancas con borde hairline (#E4E7EC) y líneas guía rojas delgadas, cada una con un número 01–06 y un pictograma lineal. Composición asimétrica, mucho aire, estética de cuaderno de campo de un urbanista. Sin texto legible, sin personas, sin autos.
```

**D — “Del ruido a la decisión” (para anuncio horizontal 16:9)**

```text
Anuncio horizontal 16:9, fondo blanco. A la izquierda, una nube densa de puntos y líneas grafito (#2C313F) que representa datos dispersos; a la derecha, una ficha blanca ordenada en seis secciones numeradas 01–06, con acentos rojos (#E43540) mínimos. Una flecha roja fina y elegante cruza de izquierda a derecha, convirtiendo el ruido en estructura. Tipografía sans serif geométrica, mucho espacio negativo, estilo editorial premium, plano, sin 3D.
```

### 2.4 Prompt negativo

```text
sin rostros, sin personas, sin manos, sin autos, sin edificios 3D, sin globos terráqueos, sin brújulas, sin pins genéricos de mapa, sin neón, sin degradados morados, sin fondo oscuro, sin textura de pizarra, sin iconos rellenos, sin saturación, sin texto ilegible, sin párrafos falsos, sin logotipos, sin marcas de agua, sin banderas, sin estilo cyberpunk, sin collage, sin desorden, sin efecto vintage, sin sombras duras
```

### 2.5 Especificaciones

| Pieza | Formato | Uso |
|---|---|---|
| Afiche | 4:5 · 1080 × 1350 px | Instagram feed, impresión A3 a 300 dpi |
| Historia / reel cover | 9:16 · 1080 × 1920 px | Instagram, TikTok |
| Anuncio horizontal | 16:9 · 1920 × 1080 px | LinkedIn, web, presentación |
| Cuadrado | 1:1 · 1080 × 1080 px | feed y carrusel |

Recomendación práctica: **generar la imagen sin texto** y montar titular, bullets y CTA en Figma, Canva o Illustrator. Los modelos de imagen suelen deformar palabras en español; la tipografía real conserva la nitidez de marca.

---

## 3. Textos listos para afiche

### 3.1 Versión principal

**Kicker**
> INTELIGENCIA TERRITORIAL PARA DECIDIR

**Titular**
> El mapa muestra el punto.
> La ficha explica la decisión.

**Subtítulo**
> GeoMetropolitano traduce 92.652 manzanas de Lima en un informe de seis secciones que cualquiera puede leer, cuestionar y auditar.

**Bullets**
- 43 distritos, 92.652 manzanas y 6 rubros con una misma lectura.
- 17.967 locales activos y 53.757 anclas urbanas cruzadas en cada punto.
- Veredicto, señales, recomendación, riesgos y fuentes. Sin cajas negras.

**CTA**
> Explora el mapa. Lee la decisión.

**Pie legal**
> Índice de oportunidad relativo al distrito. No es una proyección de ventas ni una tasación. Zonificación referencial sujeta a confirmación municipal.

### 3.2 Variantes de titular

- No te decimos dónde hay gente. Te explicamos por qué conviene.
- Datos que no se quedan en el mapa.
- Una decisión comercial que puedes auditar.
- Lima, manzana por manzana. Y una razón para cada una.
- No es un mapa bonito. Es una explicación clara.
- Del dato a la decisión, sin cajas negras.

### 3.3 Guion de anuncio (20 s)

1. “Elegir un local no debería depender de una corazonada.”
2. “GeoMetropolitano cruza 92.652 manzanas con demanda, competencia, accesibilidad y zonificación.”
3. “Y te devuelve algo mejor que un mapa: una explicación.”
4. “Veredicto, señales, recomendación, riesgos y fuentes. En una sola ficha.”
5. “GeoMetropolitano. Decide con el territorio.”

---

## 4. Reglas de comunicación

- Hablar de **explicación y trazabilidad**, no de “inteligencia artificial” como adorno.
- Nunca prometer ventas, éxito ni “el mejor local”.
- Decir siempre que el ranking es **relativo al distrito**.
- Tratar la **confianza baja** como advertencia de datos, no como mala oportunidad.
- Tratar la **oportunidad baja** como saturación del entorno, no como falta de demanda.
- Mostrar la ficha completa al menos una vez: es la prueba de que el proyecto explica.
- Cerrar con una acción simple: abrir una manzana y leer su ficha.
