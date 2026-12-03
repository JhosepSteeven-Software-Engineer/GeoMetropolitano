# GeoMetropolitano — guion completo para EXPOTEC

Guía de exposición alineada a las 5 rúbricas. Duración objetivo: **10 minutos** (con versión de 5 y de 8).
Regla de oro: cada bloque debe responder a una rúbrica y dejar una evidencia visible.

---

## 0. La historia en una línea

**GeoMetropolitano convierte 92.652 manzanas de Lima en una decisión comercial que se puede leer, cuestionar y auditar.**

El mapa muestra el punto. La ficha explica la decisión. Ese es el arco de toda la exposición.

---

## 1. Estructura y tiempos (10 min)

| Min | Bloque | Rúbrica | Qué se ve |
|---:|---|---|---|
| 0:00–0:45 | Gancho y problema | 3 y 4 | Una pregunta, una cifra, una historia |
| 0:45–1:45 | Qué es y por qué es original | 1 | Portada + mapa general |
| 1:45–3:15 | Demo en vivo | 2 | Distrito → rubro → manzana → ficha |
| 3:15–4:30 | Cómo decide sin caja negra | 1 y 2 | Ficha sección 3 y 6 |
| 4:30–6:00 | Beneficiarios e impacto | 3 | Cifras y casos de uso |
| 6:00–7:30 | Aplicabilidad, costos y usuarios | 5 | Tabla de costos y modelo |
| 7:30–8:30 | Límites y credibilidad | 3 y 4 | Lo que no prometemos |
| 8:30–10:00 | Cierre y preguntas | 4 | Frase final + demo abierta |

### Versión de 8 minutos
Recorta: 0:45 de gancho a 30 s, demo a 75 s, límites a 30 s, cierre a 30 s.

### Versión de 5 minutos
Solo cuatro bloques: problema (40 s) → demo (90 s) → impacto y costos (90 s) → cierre (30 s).
La ficha completa y el PDF quedan como evidencia en pantalla, no se recorren.

---

## 2. Guion palabra por palabra

### 2.1 Gancho (0:00–0:45) — rúbrica 3 y 4

> “Imaginen que hoy tienen que firmar el alquiler de un local. Tienen tres opciones, un presupuesto ajustado y una semana para decidir. ¿Qué miran? La calle, el tráfico, los locales de al lado. Y casi siempre deciden con una corazonada.
>
> En Lima eso significa elegir entre 92.652 manzanas. Y no existe una forma simple de comparar una con otra: los datos están repartidos en censos, planos, directorios y mapas que no se hablan entre sí.
>
> GeoMetropolitano nace de esa pregunta: **¿y si el territorio pudiera explicarte por qué un punto conviene y otro no?**”

### 2.2 Qué es y por qué es original (0:45–1:45) — rúbrica 1

> “GeoMetropolitano es un mapa de oportunidad comercial para Lima Metropolitana. Pero no es un mapa de calor más.
>
> Cruzamos seis fuentes abiertas: cartografía y estratos del INEI, censo, zonificación de la Municipalidad de Lima, anclas de salud de RENIPRESS, más de 46 mil referencias de OpenStreetMap y 10 mil locales educativos de MINEDU.
>
> Con eso calculamos un índice de oportunidad por manzana y por rubro. Y lo más importante: **no entregamos solo un número. Entregamos una ficha de seis secciones que explica ese número**.
>
> La innovación no está en pintar el mapa. Está en que cada recomendación se puede leer, cuestionar y auditar.”

**Frase para el jurado:**
> “El INEI hizo visible el territorio con datos abiertos. Nosotros hacemos visible la decisión comercial sobre ese territorio.”

### 2.3 Demo en vivo (1:45–3:15) — rúbrica 2

Pasos exactos:

1. Abrir la app ya cargada, zoom general de Lima.
2. Elegir **San Isidro** en el selector de distrito.
3. Encender la capa **manzanas** y elegir el rubro **gastronomía**.
4. Señalar el gradiente: “cada color es una oportunidad distinta, y cambia cuando cambia el rubro”.
5. Clic en una manzana con color alto o medio.
6. Leer en voz alta el popup: distrito, locales del entorno, accesibilidad, zonificación.
7. Clic en **“Ver ficha completa →”**.
8. Recorrer las seis secciones sin leer todo: veredicto, ubicación, señales, acción, puntos críticos, fuentes.
9. Cerrar con **“Imprimir / guardar PDF”** y mostrar el PDF de tres páginas ya generado.

**Qué decir mientras se hace clic:**
> “Miren lo que aparece: no dice ‘puntaje 87’. Dice qué tan buena es la oportunidad, dónde está el punto, por qué conviene o no, qué hacer ahora, qué vigilar y de dónde salió cada dato.”

**Momento “wow” (si el tiempo lo permite):**
> Cambiar el rubro de gastronomía a automotriz en la misma manzana.
> “Misma manzana. Mismo territorio. Distinta decisión. Porque el modelo penaliza la saturación de comida y premia la afinidad con la demanda escolar. No es un color arbitrario: es una regla que podemos explicar.”

**Plan de respaldo si falla internet o la demo:**
- Tener abiertas dos pestañas: la app local y el PDF.
- Tener capturas del flujo en una carpeta del escritorio.
- Tener el ZIP y el SQL listos, pero no mostrarlos salvo que pregunten.
- Nunca decir “esto normalmente funciona”. Decir: “les muestro la versión de respaldo” y seguir.

### 2.4 Cómo decide sin caja negra (3:15–4:30) — rúbrica 1 y 2

> “El índice combina cuatro dimensiones: mercado, nivel socioeconómico, ecosistema urbano y accesibilidad. Eso da una base de 0 a 100.
>
> Después aplicamos dos correcciones por rubro. Una: si ya hay mucha competencia activa, el puntaje baja. Dos: si el rubro tiene afinidad con la demanda escolar cercana, el puntaje sube. Una escuela favorece a la comida; no favorece a la venta de autos.
>
> Y aquí está la decisión de diseño más importante: **no usamos una IA generativa que decide en secreto**. Usamos un modelo determinista, con pesos documentados y una tabla de procedencia. Cualquiera puede reconstruir el resultado.
>
> Por eso la ficha tiene una sección seis: ‘De dónde salen los datos’. Campo, qué mide, fuente, organización y licencia.”

**Si preguntan por la fórmula:**
> “Está documentada en la API para auditoría. En la ficha de negocio no mostramos índices ni decimales: mostramos la lectura. El detalle técnico queda para quien quiera verificarlo.”

### 2.5 Beneficiarios e impacto (4:30–6:00) — rúbrica 3

> “¿A quién le sirve esto?
>
> Primero, al emprendedor y a la mype: puede comparar tres manzanas antes de firmar, en minutos y no en días.
>
> Segundo, a la franquicia y al retail: puede priorizar distritos con el mismo criterio, sin depender del olfato de cada gerente.
>
> Tercero, al consultor y a la inmobiliaria: puede hacer un filtro preliminar y llevar a la visita solo los puntos que valen la pena.
>
> Cuarto, al municipio y a la aceleradora: puede ver dónde falta oferta y dónde ya está saturada.
>
> Y quinto, a la academia: puede enseñar datos territoriales con un caso real, trazable y reproducible.
>
> El impacto no es ‘predecir ventas’. Es **reducir el costo de decidir mal**. Una mala elección de local no se pierde solo en el alquiler: se pierde en el tiempo, en la implementación y en la venta que no ocurrió.
>
> Hoy el sistema ya cubre 43 distritos, 92.652 manzanas, 17.967 locales activos y 53.757 anclas urbanas. Eso es una base real, no un mockup.”

**Cifra de impacto honesta:**
> “No prometemos un porcentaje de éxito. Prometemos algo más verificable: que una decisión que antes se explicaba con una corazonada ahora se explica con seis secciones y una fuente por dato.”

### 2.6 Aplicabilidad, costos y usuarios (6:00–7:30) — rúbrica 5

> “¿Se puede usar mañana? Sí. La aplicación corre en PHP 8 y MySQL sobre un hosting compartido. No depende de una API pagada para funcionar: los datos son abiertos y el mapa base tiene capa gratuita.
>
> El costo del MVP es del orden de **S/ 300 a 650 al año**: hosting, dominio y poco más. El desarrollo ya está hecho. Con **dos suscriptores de S/ 19 al mes se cubre la infraestructura del MVP**.
>
> Si crece, una versión escalada con VPS, respaldo y soporte cuesta entre **S/ 1.600 y S/ 4.000 al año**. Con **veinte suscriptores se cubre**.
>
> El modelo propuesto es freemium: ficha básica gratuita, plan Pro para el emprendedor y plan Business para franquicias y consultoras. Los municipios y universidades entran por licencia o taller. Es una propuesta, no una promesa: lo que ya está validado es que el producto funciona y que el costo de operarlo es bajo.”

**Tabla para diapositiva:**

| Concepto | MVP | Escalado |
|---|---:|---:|
| Hosting | S/ 20–45/mes | VPS S/ 90–180/mes |
| Dominio | S/ 45–60/año | S/ 45–60/año |
| SSL | S/ 0 | S/ 0 |
| Mapas | S/ 0 (capa gratuita) | S/ 0–150/mes |
| Datos | S/ 0 (abiertos) | S/ 0 |
| Mantenimiento | 4–6 h/mes propias | S/ 300–600/mes |
| **Total año 1** | **S/ 300–650** | **S/ 1.600–4.000** |

**Usuarios:**
- Emprendedor y mype.
- Franquicia y retail.
- Consultor e inmobiliaria.
- Municipio y aceleradora.
- Universidad y estudiante.

### 2.7 Límites y credibilidad (7:30–8:30) — rúbrica 3 y 4

> “Y quiero ser claro en lo que el proyecto no hace, porque eso también es parte de la calidad.
>
> El índice es relativo al distrito: no dice ‘el mejor local de Lima’. La confianza baja significa que la manzana no tiene censo, no que la oportunidad sea mala. La demanda de MINEDU es población cautiva en horario escolar, no residentes ni flujo peatonal. Los precios y alquileres son demostrativos. Y la zonificación orienta, pero la confirmación final es municipal.
>
> Preferimos decir esto en la exposición antes de que lo pregunte el jurado. Un sistema que conoce sus límites es más confiable que uno que promete todo.”

### 2.8 Cierre (8:30–10:00) — rúbrica 4

> “GeoMetropolitano no reemplaza la visita al local ni el criterio del emprendedor. Hace algo más simple y más útil: **le da al criterio una base que se puede explicar**.
>
> El mapa muestra el punto. La ficha explica la decisión.
>
> Y si mañana cualquier persona puede abrir una manzana y entender por qué conviene o no, entonces el dato territorial dejó de ser un archivo y se convirtió en una decisión.
>
> Gracias. Les muestro la ficha completa o el mapa en vivo, lo que prefieran.”

---

## 3. Mapa rúbrica → evidencia

| Rúbrica | Lo que busca el jurado | Nuestra evidencia | Frase clave |
|---|---|---|---|
| **1. Creatividad e innovación** | Propuesta original y uso novedoso | Índice por manzana y rubro; cruce de 6 fuentes abiertas; ficha narrativa de 6 secciones; modelo determinista y auditable; no existe un equivalente abierto y explicable para Lima | “La innovación no es un modelo opaco: es lograr que un dato territorial se convierta en una frase que puedes defender.” |
| **2. Calidad del proyecto** | Funciona sin fallas y diseño sólido | `f7` 6/6; 154 comprobaciones de API; 68 de interfaz; 0 violaciones de fórmula en 6 rubros; CI verde en cada push; PDF A4 de 3 páginas; diseño con paleta y jerarquía consistentes | “No es un prototipo que solo se ve bien: pasa 154 pruebas de API y 68 de interfaz.” |
| **3. Beneficio del proyecto** | Problema real, beneficiarios e impacto claros | 92.652 manzanas, 43 distritos, 17.967 locales activos; 5 perfiles de beneficiario; reducción de días de análisis a minutos; decisiones trazables | “El INEI abrió el dato del territorio; nosotros lo convertimos en una decisión que un emprendedor puede tomar un lunes.” |
| **4. Presentación** | Exposición clara | Arco problema → demo → evidencia → impacto → límites → cierre; demo de 90 s; PDF de respaldo; guion ensayado | “El mapa muestra el punto. La ficha explica la decisión.” |
| **5. Aplicabilidad** | Contexto real, costos y usuarios | Corre en hosting compartido; instalador autónomo; datos abiertos; S/ 300–650/año en MVP; modelo freemium/B2B; 5 tipos de usuario | “Se instala en un hosting compartido, sin API pagada obligatoria, y se opera con menos de S/ 650 al año.” |

---

## 4. Diapositivas sugeridas (8)

1. **Portada** — imagen generada + “GeoMetropolitano” + “El mapa muestra el punto. La ficha explica la decisión.”
2. **El problema** — 92.652 manzanas, datos dispersos, decisiones por corazonada.
3. **La propuesta** — mapa + ficha de 6 secciones; la cadena dato → señal → lectura → recomendación → fuente.
4. **Demo** — captura del mapa con un punto rojo y las 6 tarjetas; QR o enlace.
5. **Cómo decide** — 4 dimensiones + 2 ajustes; “modelo determinista, no caja negra”.
6. **Evidencia de calidad** — f7 6/6, 154 API, 68 UI, CI verde, 0 violaciones.
7. **Beneficiarios e impacto** — 5 perfiles + cifras.
8. **Aplicabilidad y costos** — tabla MVP/escalado + modelo freemium + cierre.

Consejo: ninguna diapositiva con más de 30 palabras. La ficha y el mapa son los protagonistas.

---

## 5. Preguntas probables del jurado

**¿Qué los diferencia de Google Maps?**
> Google Maps muestra dónde hay negocios. Nosotros explicamos por qué un punto conviene para un rubro, con competencia, demanda, accesibilidad, zonificación y fuentes. No competimos con el mapa: competimos con la hoja de cálculo y la corazonada.

**¿Esto es inteligencia artificial?**
> No para decidir. Es un modelo determinista con pesos documentados. La innovación es la explicabilidad, no un chatbot. Si mañana sumamos IA, sería para redactar o conversar con los datos, nunca para esconder la regla.

**¿Cómo sé que el índice no está inventado?**
> La fórmula está en la API, la ficha muestra la procedencia y la auditoría verifica 0 violaciones en los 6 rubros. Además, el ranking es relativo al distrito y se puede comparar con los cinco puntos críticos.

**¿Qué pasa si un dato está mal o falta?**
> Se marca la confianza y se muestra la fuente. Si la manzana no tiene censo, decimos “confianza baja”. Si no hay zonificación, pedimos confirmar con la municipalidad. No rellenamos el vacío con una suposición.

**¿Cómo validan que sirve para ganar dinero?**
> Todavía no lo validamos con ventas reales, y no lo vamos a inventar. Lo validado es que el dato es consistente, que el sistema funciona y que el costo de operación es bajo. El siguiente paso es un piloto con emprendedores y comparar decisiones antes y después.

**¿De dónde salen los datos y son legales?**
> De fuentes abiertas: INEI, CENEPRED, RENIPRESS, OpenStreetMap, MINEDU y la zonificación de la MML. Cada una tiene su licencia y está en la tabla de procedencia. No usamos datos personales.

**¿Cómo ganan dinero?**
> Freemium: ficha básica gratis, Pro para emprendedores, Business para franquicias y consultoras, y licencia o taller para municipios y universidades. Es una propuesta; la infraestructura se cubre con pocos suscriptores.

**¿Escala a otras ciudades?**
> Sí. El pipeline es reutilizable: se cargan las fuentes de la ciudad, se corre el ETL y se ajustan los rubros. Lima es el primer caso porque es el más complejo y el que tiene más datos abiertos.

**¿Qué falta?**
> Validación de campo con ventas y alquileres reales, más rubros, cuentas de usuario para guardar comparaciones y una capa de reportes para municipios. Lo técnico está cerrado; lo que sigue es adopción.

**¿Por qué deberían elegirlo?**
> Porque resuelve un problema real con datos reales, funciona, se puede auditar y se puede operar con un presupuesto mínimo. Y porque no promete adivinar el futuro: promete explicar el presente para decidir mejor.

---

## 6. Checklist antes de exponer

- [ ] App abierta en `http://localhost/GeoMetropolitano/` y recargada sin caché.
- [ ] Distrito y rubro de la demo ya probados.
- [ ] PDF `/tmp/opencode/ficha-negocio-v1.pdf` abierto en otra pestaña.
- [ ] Capturas del flujo en el escritorio, por si falla el proyector o la red.
- [ ] Base de datos corriendo y API respondiendo.
- [ ] Notificaciones del sistema y del navegador silenciadas.
- [ ] Zoom del navegador al 100 %; tipografía legible desde el fondo.
- [ ] Cronómetro ensayado al menos dos veces.
- [ ] Frase de cierre memorizada.
- [ ] QR al repositorio o a la demo, si hay pantalla para mostrarlo.

---

## 7. Cierre en una frase

> **GeoMetropolitano no te dice dónde está la gente. Te explica por qué un punto conviene, con qué evidencia y qué riesgo asumes.**
