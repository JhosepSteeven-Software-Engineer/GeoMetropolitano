-- GeoMetropolitano · esquema (F1)
-- BD: geometropolitano   ·  Fuente de verdad: geometria GEOMETRY + indice espacial
-- Uso: /opt/lampp/bin/mysql -uroot < db/schema.sql
-- Idempotente: solo CREATE ... IF NOT EXISTS (para recrear, usar tools/importar.php esquema --recrear)

CREATE DATABASE IF NOT EXISTS geometropolitano
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE geometropolitano;

-- ---------------------------------------------------------------
-- distrito · 43 distritos de Lima Metropolitana (data/lima.geojson)
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS distrito (
  ubigeo          CHAR(6)      NOT NULL,
  nombre          VARCHAR(100) NOT NULL,
  departamento    VARCHAR(50)  NOT NULL DEFAULT 'LIMA',
  provincia       VARCHAR(50)  NOT NULL DEFAULT 'LIMA',
  centroide_lng   DOUBLE       NULL,
  centroide_lat   DOUBLE       NULL,
  area_km2        DOUBLE       NULL,
  poblacion       INT          NULL,
  ing_prom        DOUBLE       NULL,
  nse             CHAR(1)      NULL,
  geom            GEOMETRY     NOT NULL,
  PRIMARY KEY (ubigeo),
  SPATIAL KEY sp_geom (geom)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- manzana · 92.655 features de stratos/*.json (INI 2020)
--   id            : surrogate PK (hay 3 IDMANZANA repetidos en la fuente)
--   idmanzana     : texto tal cual, sin hash (nunca colisiona). Es una LLAVE,
--                   asi que la columna es utf8mb4_bin: con la collation ci del
--                   indice unico, "Ñ" y "N" serian la misma clave y el CPV 2017
--                   trae manzanas con sufijo N y con sufijo Ñ por separado.
--   secuencia     : 1 = principal, >1 = duplicado declarado en la fuente
--   ubigeo        : DISTRICTO DECLARADO por la fuente (INEI 2020) - no se toca
--   ubigeo_geom   : distrito donde REALMENTE cae el centroide (verificado)
--   pip           : 1 dentro del distrito declarado
--                   2 borde: centroide fuera pero el poligono toca su distrito
--                   3 otro distrito: el centroide cae en otro distrito de Lima
--                   4 fuera de Lima: no cae en ninguno de los 43
--   CHECK         : leidos == insertados se valida en el importador
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS manzana (
  id             INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  idmanzana      VARCHAR(18)   CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  secuencia      TINYINT UNSIGNED NOT NULL DEFAULT 1,
  ubigeo         CHAR(6)       NOT NULL,
  ubigeo_geom    CHAR(6)       NULL,
  pip            TINYINT UNSIGNED NOT NULL DEFAULT 0,
  distrito       VARCHAR(100)  NOT NULL,
  estrato        TINYINT UNSIGNED NOT NULL,
  n_hogar        INT UNSIGNED  NULL,
  n_pob          INT UNSIGNED  NULL,
  archivo        VARCHAR(120)  NOT NULL,
  geom           GEOMETRY      NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY u_manz (idmanzana, secuencia),
  KEY k_distrito (ubigeo, estrato),
  KEY k_geom (ubigeo_geom, pip),
  KEY k_archivo (archivo),
  SPATIAL KEY sp_geom (geom),
  CONSTRAINT fk_manz_distrito FOREIGN KEY (ubigeo)
    REFERENCES distrito (ubigeo) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- via · 1.375 tramos (lima_vias.geojson) enriquecidos con el
--   Sistema Vial Metropolitano detallado (GEOGPSPERU): longitud,
--   seccion/corredor, tramo, distritos y tipo de via.
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS via (
  id         INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  oid        BIGINT UNSIGNED NOT NULL,
  nombre     VARCHAR(255)    NULL,
  clasif     VARCHAR(80)     NULL,
  tipo       VARCHAR(30)     NULL,
  svm_oid    BIGINT UNSIGNED NULL,
  long_km    DECIMAL(8,4)    NULL,
  cod_secc   VARCHAR(20)     NULL,
  tramo_vial VARCHAR(255)    NULL,
  dist_via   VARCHAR(255)    NULL,
  tipo_via   VARCHAR(30)     NULL,
  geom       GEOMETRY        NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY u_oid (oid),
  KEY k_nombre (nombre),
  KEY k_cod_secc (cod_secc),
  SPATIAL KEY sp_geom (geom)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migracion idempotente para BD ya creadas (MariaDB 10.4).
ALTER TABLE via
  ADD COLUMN IF NOT EXISTS svm_oid    BIGINT UNSIGNED NULL AFTER tipo,
  ADD COLUMN IF NOT EXISTS long_km    DECIMAL(8,4)    NULL AFTER svm_oid,
  ADD COLUMN IF NOT EXISTS cod_secc   VARCHAR(20)     NULL AFTER long_km,
  ADD COLUMN IF NOT EXISTS tramo_vial VARCHAR(255)    NULL AFTER cod_secc,
  ADD COLUMN IF NOT EXISTS dist_via   VARCHAR(255)    NULL AFTER tramo_vial,
  ADD COLUMN IF NOT EXISTS tipo_via   VARCHAR(30)     NULL AFTER dist_via,
  ADD KEY IF NOT EXISTS k_cod_secc (cod_secc);
ALTER TABLE via MODIFY COLUMN tramo_vial VARCHAR(255) NULL;

-- ---------------------------------------------------------------
-- fuente · catalogo de datasets (F1): una fila por dataset que
--   entra o va a entrar al sistema. Quien lo trajo, de cuando es,
--   licencia, fichero original, cuantas filas trae y su estado.
--   El estado "pendiente" documenta datasets ya descargados y
--   todavia no ingeridos (p. ej. censo-cpv-2017).
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS fuente (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  clave          VARCHAR(40)   NOT NULL,
  nombre         VARCHAR(140)  NOT NULL,
  organizacion   VARCHAR(100)  NOT NULL,
  licencia       VARCHAR(80)   NOT NULL,
  referencia     VARCHAR(40)   NULL,       -- periodo de los datos (2017, 2020-12, ...)
  fichero        VARCHAR(255)  NULL,       -- ruta relativa al proyecto
  tamano_bytes   BIGINT UNSIGNED NULL,
  filas          INT UNSIGNED  NULL,       -- features/filas del fichero fuente
  estado         ENUM('pendiente','en_ingesta','ok','descartado') NOT NULL DEFAULT 'pendiente',
  fecha_ingesta  DATE          NULL,
  notas          VARCHAR(255)  NULL,
  PRIMARY KEY (id),
  UNIQUE KEY u_fuente_clave (clave)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- ancla · catalogo de servicios de accesibilidad (F5/4a dimension).
--   Un punto por establecimiento de salud (RENIPRESS) u otro ancla
--   futura (educacion, transporte). La geometria es POINT (WGS84)
--   con indice espacial: el conteo por manzana se hace por contencion
--   puntual indexada, igual que empresa (F3).
--   tipo: salud | educacion | transporte. subtipo: categoria de la
--   fuente (I-1, I-2, II-2...). codigo: clave de la fuente (COD_IPRESS).
--   estado: ACTIVO/BAJA... de la fuente (se conserva, no se filtra al
--   ingerir; el scoring usa solo estado ACTIVO para las anclas vivas).
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ancla (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tipo        ENUM('salud','educacion','transporte','servicios','ocio','deporte','turismo') NOT NULL,
  subtipo     VARCHAR(60)  NULL,
  codigo      VARCHAR(40)  NOT NULL,          -- clave de la fuente (COD_IPRESS)
  nombre      VARCHAR(200) NULL,
  ubigeo      CHAR(6)      NULL,              -- distrito declarado por la fuente
  categoria   VARCHAR(20)  NULL,              -- I-1, I-2, II-2, ... (RENIPRESS)
  estado      VARCHAR(40)  NULL,              -- ACTIVO, BAJA DEFINITIVA, ...
  fuente_id   INT UNSIGNED NULL,
  geom        POINT        NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY u_ancla_cod (tipo, codigo),
  KEY k_ancla_ubigeo (ubigeo),
  KEY k_ancla_estado (estado),
  SPATIAL KEY sp_ancla_geom (geom),
  CONSTRAINT fk_ancla_fuente FOREIGN KEY (fuente_id)
    REFERENCES fuente (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- minedu_local · padrón COMPLETO de locales educativos activos con
--   estadistica/talumno, tdocente, tseccion e imputado de ESCALE.
--   Se guarda aparte de `ancla` porque esa tabla solo conserva los locales
--   que OSM no cubría (2.018 de 10.009); descartar los otros nos quitaría
--   el 80 % de la población cautiva que queremos medir.
--   Una fila por codlocal (único en el padrón, verificado sobre 10.009).
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS minedu_local (
  codlocal      VARCHAR(40)  NOT NULL,          -- clave del padrón ESCALE
  ubigeo        CHAR(6)      NULL,
  nombre        VARCHAR(200) NULL,
  direccion     VARCHAR(250) NULL,
  area          VARCHAR(20)  NULL,
  niveles       VARCHAR(120) NULL,
  instituciones SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  alumnos       INT UNSIGNED NOT NULL DEFAULT 0, -- estadistica/talumno (suma por codlocal)
  docentes      INT UNSIGNED NOT NULL DEFAULT 0, -- estadistica/tdocente
  secciones     INT UNSIGNED NOT NULL DEFAULT 0, -- estadistica/tseccion
  imputado      TINYINT UNSIGNED NULL,          -- 1/2 = dato imputado por ESCALE
  fuente_id     INT UNSIGNED NULL,
  geom          POINT        NOT NULL,
  PRIMARY KEY (codlocal),
  KEY k_minedu_local_ubigeo (ubigeo),
  SPATIAL KEY sp_minedu_local_geom (geom),
  CONSTRAINT fk_minedu_local_fuente FOREIGN KEY (fuente_id)
    REFERENCES fuente (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- importacion_log · trazabilidad: cada archivo importado deja fila
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS importacion_log (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  paso        VARCHAR(30)  NOT NULL,
  archivo     VARCHAR(160) NULL,
  ubigeo      CHAR(6)      NULL,
  leidos      INT          NOT NULL DEFAULT 0,
  insertados  INT          NOT NULL DEFAULT 0,
  descartados INT          NOT NULL DEFAULT 0,
  detalle     TEXT         NULL,
  ok          TINYINT(1)   NOT NULL DEFAULT 1,
  creado      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY k_paso (paso, ok)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- diccionario · que significa cada columna de cada tabla
--   (tabla, columna) es unico. categoria agrupa para la UI:
--   demografia | socioecon | geografia | negocio | sistema
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS diccionario (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tabla       VARCHAR(64)  NOT NULL,
  columna     VARCHAR(64)  NOT NULL,
  tipo        VARCHAR(48)  NOT NULL,       -- tipo logico: entero, texto, decimal, geometria...
  descripcion VARCHAR(255) NOT NULL,
  unidad      VARCHAR(40)  NULL,           -- soles, personas, m2, m, %, ...
  categoria   ENUM('demografia','socioecon','geografia','negocio','sistema') NOT NULL DEFAULT 'sistema',
  fuente_id   INT UNSIGNED NULL,
  visible_ui  TINYINT(1)   NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY u_dic_col (tabla, columna),
  KEY k_dic_fuente (fuente_id),
  CONSTRAINT fk_dic_fuente FOREIGN KEY (fuente_id) REFERENCES fuente (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- manzana_censo · CPV 2017 por manzana (F2)
--   71.270 features del Censo 2017 cruzados 1:1 con manzana.idmanzana
--   (llave exacta de 15 caracteres; el cruce por prefijo de 14 colisiona
--   5.394 grupos y NO se usa).
--   No se guarda la geometria: la manzana destino ya tiene poligono y
--   ahorra ~100 MB. Los 4 campos constantes de la fuente (fuente, obs,
--   descargar, contacto) se documentan en la tabla `fuente`, no se
--   duplican en 71.270 filas.
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS manzana_censo (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  idmanzana    VARCHAR(15)  CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, -- llave INEI (15 caracteres; binaria, igual que manzana)
  manzana_id   INT UNSIGNED NOT NULL,   -- FK -> manzana.id (secuencia=1)
  departamen   VARCHAR(40) NOT NULL,
  provincia    VARCHAR(40) NOT NULL,
  distrito     VARCHAR(60) NOT NULL,
  nomccpp      VARCHAR(80) NOT NULL,
-- vivienda y poblacion
  num_viv_pa   INT UNSIGNED  NOT NULL,
  c5_p2_1      INT UNSIGNED  NOT NULL,
  c5_p2_2      INT UNSIGNED  NOT NULL,
  pob_total    INT UNSIGNED  NOT NULL,
  grupos_eda   INT UNSIGNED  NOT NULL,
  grupos_e_1   INT UNSIGNED  NOT NULL,
  grupos_e_2   INT UNSIGNED  NOT NULL,
  grupos_e_3   INT UNSIGNED  NOT NULL,
  grupos_e_4   INT UNSIGNED  NOT NULL,
-- tipo de vivienda
  c2_p1_1      INT UNSIGNED  NOT NULL,
  c2_p1_2      INT UNSIGNED  NOT NULL,
  c2_p1_3      INT UNSIGNED  NOT NULL,
  c2_p1_4      INT UNSIGNED  NOT NULL,
  c2_p1_5      INT UNSIGNED  NOT NULL,
  c2_p1_6      INT UNSIGNED  NOT NULL,
  c2_p1_7      INT UNSIGNED  NOT NULL,
  c2_p1_8      INT UNSIGNED  NOT NULL,
-- paredes exteriores
  c2_p3_1      INT UNSIGNED  NOT NULL,
  c2_p3_2      INT UNSIGNED  NOT NULL,
  c2_p3_3      INT UNSIGNED  NOT NULL,
  c2_p3_4      INT UNSIGNED  NOT NULL,
  c2_p3_5      INT UNSIGNED  NOT NULL,
  c2_p3_6      INT UNSIGNED  NOT NULL,
  c2_p3_7      INT UNSIGNED  NOT NULL,
  c2_p3_8      INT UNSIGNED  NOT NULL,
  c2_p3_9      INT UNSIGNED  NOT NULL,
-- pisos
  c2_p5_1      INT UNSIGNED  NOT NULL,
  c2_p5_2      INT UNSIGNED  NOT NULL,
  c2_p5_3      INT UNSIGNED  NOT NULL,
  c2_p5_4      INT UNSIGNED  NOT NULL,
  c2_p5_5      INT UNSIGNED  NOT NULL,
  c2_p5_6      INT UNSIGNED  NOT NULL,
  c2_p5_7      INT UNSIGNED  NOT NULL,
-- agua
  c2_p6_1      INT UNSIGNED  NOT NULL,
  c2_p6_2      INT UNSIGNED  NOT NULL,
  c2_p6_3      INT UNSIGNED  NOT NULL,
  c2_p6_4      INT UNSIGNED  NOT NULL,
  c2_p6_5      INT UNSIGNED  NOT NULL,
  c2_p6_6      INT UNSIGNED  NOT NULL,
  c2_p6_7      INT UNSIGNED  NOT NULL,
  c2_p6_8      INT UNSIGNED  NOT NULL,
-- desague / servicio higienico
  c2_p10_1     INT UNSIGNED  NOT NULL,
  c2_p10_2     INT UNSIGNED  NOT NULL,
  c2_p10_3     INT UNSIGNED  NOT NULL,
  c2_p10_4     INT UNSIGNED  NOT NULL,
  c2_p10_5     INT UNSIGNED  NOT NULL,
  c2_p10_6     INT UNSIGNED  NOT NULL,
  c2_p10_7     INT UNSIGNED  NOT NULL,
  c2_p10_8     INT UNSIGNED  NOT NULL,
-- alumbrado
  c2_p11_1     INT UNSIGNED  NOT NULL,
  c2_p11_2     INT UNSIGNED  NOT NULL,
-- metadato de la fuente
  objectid_1   INT UNSIGNED  NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY u_censo_idmanzana (idmanzana),
  KEY k_censo_manzana (manzana_id),
  CONSTRAINT fk_censo_manzana FOREIGN KEY (manzana_id)
    REFERENCES manzana (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- manzana_indicador · capa analitica (F3): el "feature store".
--   Una fila por manzana con secuencia=1 (92.652). Integra las fuentes
--   ya ingeridas en indicadores listos para consumir:
--     - demografia y vivienda del CPV 2017 (manzana_censo)
--     - estrato socioeconomico INEI 2020 (manzana.estrato)
--     - area y densidad (geometria de manzana)
--     - actividad economica (empresa por contencion en la manzana)
--   Calidad explicita: tiene_censo separa las 71.270 con censo de las
--   21.382 sin censo. Esas ultimas dejan los indicadores de poblacion en
--   NULL (no en 0) y con tiene_censo=0, para no inventar habitantes.
--   Los indicadores son DATO CALCULADO por nosotros: no cuelgan de una
--   fuente_id, sino de las fuentes que los alimentan (lo dice la descripcion).
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS manzana_indicador (
  manzana_id           INT UNSIGNED NOT NULL,          -- FK -> manzana.id (secuencia=1)
  idmanzana            VARCHAR(18)  CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  ubigeo               CHAR(6)      NOT NULL,
  estrato              TINYINT UNSIGNED NOT NULL,
  tiene_censo          TINYINT(1)   NOT NULL DEFAULT 0,
  area_km2             DOUBLE       NULL,
  pob_total            INT UNSIGNED NULL,              -- NULL si no hay censo
  pob_densidad_km2     DOUBLE       NULL,
  ratio_h_m            DOUBLE       NULL,
  pct_0_14             DOUBLE       NULL,
  pct_15_29            DOUBLE       NULL,
  pct_30_44            DOUBLE       NULL,
  pct_45_64            DOUBLE       NULL,
  pct_65_mas           DOUBLE       NULL,
  viviendas            INT UNSIGNED NULL,
  tam_hogar_prom       DOUBLE       NULL,
  pct_agua_red         DOUBLE       NULL,
  pct_desague_red      DOUBLE       NULL,
  pct_electricidad     DOUBLE       NULL,
  idx_calidad_vivienda DOUBLE       NULL,              -- 0..100 (calidad de vivienda CPV 2017)
  n_locales            INT UNSIGNED NOT NULL DEFAULT 0,
  n_giros              INT UNSIGNED NOT NULL DEFAULT 0,
  locales_por_1000hab  DOUBLE       NULL,
  locales_por_km2      DOUBLE       NULL,
  -- accesibilidad (4a dimension): anclas de servicios en radio de influencia.
  -- n_salud/n_educacion/n_transporte/n_servicios/n_ocio/n_deporte/n_turismo
  -- cuentan anclas ACTIVAS CONTENIENDO el punto (las que caen dentro del
  -- poligono); n_ancla_radio cuenta las anclas ACTIVAS a <= RADIO_M (500 m)
  -- del centroide, con un piso igual a las contenidas, y es lo que alimenta
  -- `accesibilidad`.
  n_salud              INT UNSIGNED NOT NULL DEFAULT 0,
  n_educacion          INT UNSIGNED NOT NULL DEFAULT 0,
  n_transporte         INT UNSIGNED NOT NULL DEFAULT 0,
  n_servicios          INT UNSIGNED NOT NULL DEFAULT 0, -- farmacias, mercados, parques, ...
  n_ocio               INT UNSIGNED NOT NULL DEFAULT 0, -- cines, teatros, museos, malls, ...
  n_deporte            INT UNSIGNED NOT NULL DEFAULT 0, -- canchas, gimnasios, estadios, ...
  n_turismo            INT UNSIGNED NOT NULL DEFAULT 0, -- hoteles, hostales, atracciones, ...
  n_ancla_radio        INT UNSIGNED NOT NULL DEFAULT 0, -- anclas ACTIVAS a <=500 m del centroide
  accesibilidad        DOUBLE       NULL,              -- 0..100 (percentil de n_ancla_radio)
  -- demanda cautiva (4c dimension): locales educativos del padron ESCALE a
  -- <= RADIO_DEMANDA_M (300 m) del centroide. Poblacion cautiva en horario
  -- escolar (alumnos + docentes), NO residentes ni flujo peatonal.
  n_educ_radio         INT UNSIGNED NOT NULL DEFAULT 0,
  alumnos_radio        INT UNSIGNED NOT NULL DEFAULT 0,
  docentes_radio       INT UNSIGNED NOT NULL DEFAULT 0,
  demanda              DOUBLE       NULL,              -- 0..100 (percentil de alumnos_radio)
  -- uso de suelo (capa de permisos, paso `uso`): poligono de zonificacion que
  -- contiene el centroide. NULL = manzana fuera de la capa / sin poligono.
  uso                  VARCHAR(16)  NULL,              -- residencial, comercial, industrial, ...
  uso_zona             VARCHAR(160) NULL,              -- clase oficial (sclas_zoni)
  uso_comercio         TINYINT UNSIGNED NULL,          -- 0 no permitido · 1 condicionado · 2 pleno
  actualizado          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (manzana_id),
  UNIQUE KEY u_ind_idmanzana (idmanzana),
  KEY k_ind_ubigeo (ubigeo),
  KEY k_ind_estrato (estrato),
  KEY k_ind_accesibilidad (accesibilidad),
  KEY k_ind_uso (uso),
  CONSTRAINT fk_ind_manzana FOREIGN KEY (manzana_id)
    REFERENCES manzana (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migracion idempotente (MariaDB 10.4).
ALTER TABLE manzana_indicador
  ADD COLUMN IF NOT EXISTS n_salud         INT UNSIGNED NOT NULL DEFAULT 0 AFTER locales_por_km2,
  ADD COLUMN IF NOT EXISTS n_educacion     INT UNSIGNED NOT NULL DEFAULT 0 AFTER n_salud,
  ADD COLUMN IF NOT EXISTS n_transporte    INT UNSIGNED NOT NULL DEFAULT 0 AFTER n_educacion,
  ADD COLUMN IF NOT EXISTS n_servicios     INT UNSIGNED NOT NULL DEFAULT 0 AFTER n_transporte,
  ADD COLUMN IF NOT EXISTS n_ocio          INT UNSIGNED NOT NULL DEFAULT 0 AFTER n_servicios,
  ADD COLUMN IF NOT EXISTS n_deporte       INT UNSIGNED NOT NULL DEFAULT 0 AFTER n_ocio,
  ADD COLUMN IF NOT EXISTS n_turismo       INT UNSIGNED NOT NULL DEFAULT 0 AFTER n_deporte,
  ADD COLUMN IF NOT EXISTS accesibilidad   DOUBLE NULL AFTER n_ancla_radio,
  ADD COLUMN IF NOT EXISTS n_educ_radio    INT UNSIGNED NOT NULL DEFAULT 0 AFTER accesibilidad,
  ADD COLUMN IF NOT EXISTS alumnos_radio   INT UNSIGNED NOT NULL DEFAULT 0 AFTER n_educ_radio,
  ADD COLUMN IF NOT EXISTS docentes_radio  INT UNSIGNED NOT NULL DEFAULT 0 AFTER alumnos_radio,
  ADD COLUMN IF NOT EXISTS demanda         DOUBLE NULL AFTER docentes_radio,
  ADD COLUMN IF NOT EXISTS uso             VARCHAR(16) NULL AFTER demanda,
  ADD COLUMN IF NOT EXISTS uso_zona        VARCHAR(160) NULL AFTER uso,
  ADD COLUMN IF NOT EXISTS uso_comercio    TINYINT UNSIGNED NULL AFTER uso_zona,
  ADD KEY IF NOT EXISTS k_ind_accesibilidad (accesibilidad),
  ADD KEY IF NOT EXISTS k_ind_uso (uso);

-- ---------------------------------------------------------------
-- manzana_score · capa analitica (F4): indice de oportunidad comercial.
--   Una fila por manzana (92.652), resultado del paso `scoring`.
--   IOC (0-100) = 0,35*Mercado + 0,25*NivelSocioeconomico + 0,20*Ecosistema
--                 + 0,20*Accesibilidad,
--   con cada componente en rango percentil 0-100 y re-normalizado por las
--   dimensiones disponibles (sin censo solo Ecosistema + Accesibilidad ->
--   confianza 'baja'). Accesibilidad = P(anclas de salud+educacion+transporte
--   en la manzana), disponible para TODAS las manzanas (no depende del censo).
--   Por rubro: competidores del mismo rubro en la manzana (comp_*), su
--   percentil (sat_*, 0..1) y el indice ajustado
--   ioc_* = clamp(0..100, base - 30*sat_* + 12*afin_*dem/100), con afinidad
--   por rubro (gastronomia 1,00 ... automotriz 0,05). Competencia = locales
--   activos. Pesos y formula documentados en el diccionario y MAÑANA.md (F4).
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS manzana_score (
  manzana_id           INT UNSIGNED NOT NULL,          -- FK -> manzana.id (secuencia=1)
  ubigeo               CHAR(6)      NOT NULL,
  estrato              TINYINT UNSIGNED NOT NULL,
  confianza            ENUM('alta','baja') NOT NULL DEFAULT 'baja',  -- alta: censo completo
  ioc_base             DOUBLE       NULL,              -- 0..100 (sin ajuste de competencia)
  acc                  DOUBLE       NULL,              -- 0..100 (accesibilidad, 4a dimension)
  dem                  DOUBLE       NULL,              -- 0..100 (demanda cautiva, 4c dimension)
  comp_cuidado    INT UNSIGNED NOT NULL DEFAULT 0,
  comp_gastronomia     INT UNSIGNED NOT NULL DEFAULT 0,
  comp_alimentos       INT UNSIGNED NOT NULL DEFAULT 0,
  comp_salud           INT UNSIGNED NOT NULL DEFAULT 0,
  comp_financiero      INT UNSIGNED NOT NULL DEFAULT 0,
  comp_automotriz      INT UNSIGNED NOT NULL DEFAULT 0,
  sat_cuidado     DOUBLE NOT NULL DEFAULT 0,           -- percentil 0..1 de comp
  sat_gastronomia      DOUBLE NOT NULL DEFAULT 0,
  sat_alimentos        DOUBLE NOT NULL DEFAULT 0,
  sat_salud            DOUBLE NOT NULL DEFAULT 0,
  sat_financiero       DOUBLE NOT NULL DEFAULT 0,
  sat_automotriz       DOUBLE NOT NULL DEFAULT 0,
  ioc_cuidado     DOUBLE NULL,                          -- max(0, ioc_base - 30*sat)
  ioc_gastronomia      DOUBLE NULL,
  ioc_alimentos        DOUBLE NULL,
  ioc_salud            DOUBLE NULL,
  ioc_financiero       DOUBLE NULL,
  ioc_automotriz       DOUBLE NULL,
  actualizado          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (manzana_id),
  KEY k_score_ubigeo (ubigeo),
  KEY k_score_estrato (estrato),
  KEY k_score_ioc_base (ioc_base),
  CONSTRAINT fk_score_manzana FOREIGN KEY (manzana_id)
    REFERENCES manzana (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Migracion idempotente (MariaDB 10.4).
ALTER TABLE manzana_score
  ADD COLUMN IF NOT EXISTS acc DOUBLE NULL AFTER ioc_base,
  ADD COLUMN IF NOT EXISTS dem DOUBLE NULL AFTER acc;

-- ---------------------------------------------------------------
-- uso_suelo + uso_zona · capa de PERMISOS / uso de suelo (paso `uso`).
--
--   uso_suelo: los poligonos de zonificacion vigente de Lima Metropolitana
--   publicados por la OGIT en su FeatureServer de ArcGIS
--   (Zonficacion_Urbana_Vigente_LM_03022026, 108.602 poligonos) con su clase
--   oficial (sclas_zoni) y su etiqueta (CZ, CV, RDM, VT, I2...). Es la capa
--   que responde "aqui puedo poner un negocio?" antes de mirar competencia.
--
--   uso_zona: mapa CURADO de cada clase -> uso general y nivel de comercio
--   permitido (0 no · 1 condicionado · 2 pleno), con la regla de la taxonomia
--   propia que lo asigno. Si llega una clase sin regla, el paso `uso` se
--   detiene en lugar de dejarla clasificada en silencio.
-- ---------------------------------------------------------------
CREATE TABLE IF NOT EXISTS uso_suelo (
  id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  objeto_id INT UNSIGNED  NOT NULL,                   -- OBJECTID de la fuente
  codigo    VARCHAR(30)   NOT NULL DEFAULT "",        -- CZ, CV, RDM, VT, I2...
  clase     VARCHAR(160)  NOT NULL,                   -- sclas_zoni (clase oficial)
  etiqueta  VARCHAR(200)  NOT NULL DEFAULT "",        -- codigo + nombre
  geom      GEOMETRY      NOT NULL,                   -- poligono WGS84 (SRID 0)
  PRIMARY KEY (id),
  UNIQUE KEY u_uso_objeto (objeto_id),
  KEY k_uso_clase (clase),
  SPATIAL KEY s_uso_geom (geom)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS uso_zona (
  zona     VARCHAR(160)     NOT NULL,                 -- = uso_suelo.clase
  uso      VARCHAR(16)      NOT NULL,                 -- residencial, comercial, ...
  comercio TINYINT UNSIGNED NOT NULL,                 -- 0 no · 1 condicionado · 2 pleno
  regla    VARCHAR(40)      NOT NULL,                 -- regla que asigno uso/comercio
  PRIMARY KEY (zona),
  KEY k_uso_zona_uso (uso)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
