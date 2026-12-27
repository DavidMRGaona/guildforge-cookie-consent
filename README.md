# GuildForge - Módulo de consentimiento de cookies

Gestión del consentimiento de cookies conforme al RGPD para GuildForge: banner configurable, categorías de cookies, inyección de scripts según el consentimiento del visitante y soporte para Google Consent Mode v2 y Google Tag Manager.

## Características

- Banner de cookies configurable (posición, diseño, tema, colores y textos) con modal de preferencias por categoría
- Categorías de cookies con el detalle de cada cookie y los scripts que dependen de ella
- Inyección de scripts en las páginas según las categorías aceptadas
- Google Consent Mode v2 (valores por defecto y actualización al consentir) y Google Tag Manager
- Versionado de la configuración: al crear o editar categorías y al crear, editar o eliminar cookies o scripts se vuelve a pedir el consentimiento (si está activado)
- Registro de consentimientos con identificador anónimo de visitante, usuario autenticado si lo hay e IP con hash
- Panel de administración para categorías, cookies, scripts, consulta de consentimientos y ajustes del banner
- Widget de estadísticas de consentimiento en el escritorio del panel

## Requisitos

- GuildForge core `^3.128.0`
- PHP >= 8.5, Laravel >= 13, Filament 5

El core rechaza el módulo si no se cumplen (`module.json` → `requires`).

Las fechas se guardan en la zona de almacenamiento del sitio (UTC cuando el core lo indica) y se muestran, filtran y cuentan en la zona de visualización (Europe/Madrid): el filtro «Consentimientos de hoy» y la caducidad en días naturales usan el día del sitio. El módulo declara `"storesUtc": true`.

## Instalación

1. Descarga `cookie-consent-X.Y.Z.zip` de la última release de `DavidMRGaona/guildforge-cookie-consent` en GitHub.
2. En el panel, activa el modo mantenimiento (**Configuración del sitio** → pestaña **Mantenimiento**).
3. En **Módulos**, pulsa **Instalar / actualizar** y sube el ZIP.
4. Pulsa **Habilitar** en el módulo: la primera vez ejecuta sus migraciones y seeders, que crean las categorías por defecto y los ajustes iniciales del banner.
5. Desactiva el modo mantenimiento.

Las versiones nuevas se aplican desde **Actualizaciones de módulos** (también con el modo mantenimiento activo) o con `php artisan module:update cookie-consent`. Los ajustes del banner se guardan en la base de datos, así que se conservan al actualizar.

### En desarrollo

Con el repositorio clonado en `src/modules/cookie-consent`:

```bash
php artisan module:discover
php artisan module:enable cookie-consent
```

Los componentes Vue se compilan con las herramientas del core, desde `src/`:

```bash
docker exec guildforge_node npm run build:module -- cookie-consent
```

En las releases los assets los compila el CI y van dentro del ZIP.

## Uso

### Panel de administración

Una vez habilitado, el grupo **Configuración** del panel muestra:

- **Cookies**: categorías de cookies, con las cookies y los scripts de cada una en su ficha. Las categorías del sistema no se pueden eliminar.
- **Consentimientos**: consulta de los consentimientos registrados (solo lectura), con filtros por método, usuario autenticado y consentimientos de hoy.
- **Banner de cookies**: ajustes del banner (ver [Configuración](#configuración)).

### Datos personales y conservación

La fuente `cookie-consent.consents` entrega en la copia de los datos de una persona las elecciones hechas con su cuenta. Al anonimizarla, las filas se quedan como prueba del consentimiento (art. 7.1 RGPD) sin cuenta, sin hash de IP ni user agent y con un identificador de visitante nuevo en cada una. Guardar una elección toma antes la fila de la cuenta, así que una que llega mientras se anonimiza se guarda ya anonimizada.

`cookie-consent:clean-consents` (diario) borra lo caducado hace más del plazo `cookie_consent_log` de **Privacidad** (3 años por defecto, desde `expires_at`; si no se puede leer, no borra nada) y desliga lo que siga unido a una cuenta anonimizada o borrada.

### Política de privacidad

Lo que la política de privacidad del sitio dice de las elecciones sobre las cookies está en `src/Infrastructure/Legal/CookieConsentPolicyPieces.php` (contrato del core `docs/modules/privacy-policy-pieces.md`), solo en castellano y sin `lang/`. **Si cambia qué datos se guardan, cuánto tiempo o quién los ve, hay que repasar ese texto en el mismo cambio.** `tests/Feature/Legal/PrivacyPolicyPiecesTest.php` compara sus frases con lo que hace el código.

### Widget del escritorio

**Estadísticas de consentimiento** muestra el total de consentimientos y el desglose por método de consentimiento. Solo lo ven los usuarios con el permiso `cookie_consents.view_any`; se activa, desactiva u ordena en **Panel de control**.

### Banner

El banner se inyecta automáticamente al final de cada página (slot `after-footer`) y abre `CookieSettingsModal` para elegir categorías. Se muestra mientras el visitante no haya consentido, cuando el consentimiento caduca o, si `reconsent_on_change` está activo, cuando cambia la versión de la configuración. Las preferencias se guardan en el navegador (`localStorage` y cookie `guildforge_cookie_consent`) y se registran en el servidor.

### Cookies declaradas por otros módulos

Un módulo que usa cookies propias las declara en el registro del core (core ^3.18) y este módulo las lee para que aparezcan en la categoría que corresponda del banner. El módulo que declara no depende de `cookie-consent` ni importa sus clases: sin este módulo instalado, nadie lee la lista.

```php
use App\Application\Cookies\DTOs\DeclaredCookieDTO;
use App\Application\Cookies\Services\CookieDeclarationRegistryInterface;

$this->callAfterResolving(CookieDeclarationRegistryInterface::class, function (CookieDeclarationRegistryInterface $registry): void {
    $registry->declare(new DeclaredCookieDTO(name: '...', categorySlug: 'preferences', provider: '...', purpose: '...', duration: '90 días'));
});
```

La finalidad (`purpose`) se muestra bajo el nombre de cada cookie en la lista desplegable del modal de preferencias, así que conviene que explique para qué sirve esa cookie en concreto y no solo su categoría.

`DeclaredCookieDTO` también acepta `type` (`App\Domain\Cookies\Enums\CookieType`, por defecto `FirstParty`), que se guarda como el tipo de cookie de este módulo con el mismo valor. Declarar dos veces el mismo nombre sustituye la declaración anterior.

- **Cuándo se crean.** `DeclaredCookieSynchronizerInterface::sync()` crea las cookies declaradas que aún no existen. Se ejecuta tras las migraciones (no en rollbacks ni con `--pretend`), cada hora desde el programador de tareas (cubre habilitar un módulo desde el panel o instalar `cookie-consent`) y a mano con `php artisan cookie-consent:sync-declared-cookies`. Un fallo de la sincronización se registra y nunca interrumpe `migrate`.
- **Nunca actualiza filas existentes.** Si ya hay una cookie con ese nombre no se toca, así que los cambios hechos en el panel se conservan. Una cookie declarada en una categoría que no existe se omite y se registra un aviso.
- **Versión de la configuración.** Cada sincronización que crea al menos una cookie sube la versión una sola vez (no una por cookie), de modo que se vuelve a pedir el consentimiento si `reconsent_on_change` está activo. Las sincronizaciones posteriores, sin cookies nuevas, no la modifican.

### Consultar el consentimiento desde el navegador

El banner es el proveedor del contrato de consentimiento del core (`@/contracts/cookieConsent`, core ^3.19): se registra con `registerCookieConsentProvider()` (y retira el registro al desmontarse el banner, con la función que devuelve, core ^3.77) y avisa con `notifyCookieConsentChanged()` cuando cambian su configuración, sus categorías o si el banner se muestra (también en cada visita, sin que eso cuente como decisión). Con la pestaña abierta, si llega una configuración nueva en una visita de Inertia (versión distinta o decisión caducada por los días de validez), el banner vuelve a mostrarse y `hasDecided()` pasa a `false`. La caducidad con la pestaña abierta se nota en la siguiente visita de Inertia, sin temporizador. Una respuesta dada en otra pestaña oculta el banner abierto en la siguiente visita; quienes esperan se enteran por el aviso de cambio (`hasDecided()`), no por `onCookieConsentDecided()`. Si el navegador no puede guardar la respuesta (almacenamiento bloqueado o lleno), el banner usa la última respuesta dada en la página, y la misma respuesta es la que ven los demás módulos con `hasCookieConsent()` (guardada primero; si no hay nada legible, la de la página), así que no vuelve a preguntar en cada visita ni queda oculto mientras los módulos ven «sin consentimiento». Si cambia la versión de la configuración, vuelve a ser «sin consentimiento». Declara ante el core que es el proveedor (`providesCookieConsent()` en su `ServiceProvider`, prop compartida `cookieConsentModule`, core ^3.75), implementa `hasDecided()` («el banner no está esperando respuesta»: se respondió, o no se muestra, por ejemplo porque su configuración no llegó) y llama a `notifyCookieConsentDecided()` solo cuando el visitante acepta todo, rechaza todo o guarda preferencias, desde el banner o desde la ventana de preferencias. Así `whenConsentDecided()` permite a otros módulos (las ventanas emergentes de anuncios) esperar a que se responda al banner. Los demás módulos no nombran este módulo: preguntan al core con `hasCookieConsent('preferences')`, que es reactiva y, sin este módulo en la página, responde «sin consentimiento». El uso está en la guía de módulos del core, «Cookie consent in the browser».

La respuesta del banner:

- `true` para las categorías obligatorias, siempre que el banner tenga cargadas la configuración y las categorías (sin ellas, `false` para cualquier slug).
- Para las demás, `true` solo si hay un consentimiento guardado, no ha caducado (`validity_days`), coincide con la versión de la configuración (si `reconsent_on_change` está activo) y la categoría está aceptada.
- Un slug desconocido devuelve `false`.

### Rutas

Rutas web (middleware `web`, con CSRF):

```
GET    /consentimiento-cookies/categorias      # Categorías con sus cookies (JSON)
GET    /consentimiento-cookies/configuracion   # Configuración del banner (JSON)
POST   /consentimiento-cookies/consentir       # Guardar las preferencias de consentimiento
```

El POST requiere:
- `visitor_id` (UUID, obligatorio)
- `preferences` (objeto `slug de categoría => booleano`, obligatorio)
- `config_version` (entero, obligatorio)
- `consent_method` (`banner`, `settings_page` o `api`; opcional, por defecto `banner`)

El banner siempre envía `banner`.

### Middleware

`InjectCookieScripts` se añade al grupo `web` y actúa en las respuestas HTML. Lee la cookie `guildforge_cookie_consent` y la ignora, como el banner, si el consentimiento ha caducado (`consent_validity_days`) o, con `reconsent_on_change` activo, si se dio para otra versión de la configuración. Añade:

- en `<head>`: los valores por defecto de Consent Mode y, si el visitante ya eligió, su actualización con las categorías aceptadas (si Consent Mode está activo), el contenedor de GTM (si está activo y tiene ID) y los scripts de cabecera de las categorías aceptadas;
- al empezar `<body>`: el `noscript` de GTM y los scripts de esa posición de las categorías aceptadas;
- antes de `</body>`: los scripts de esa posición de las categorías aceptadas.

La cookie se escribe en el navegador y el módulo la excluye del cifrado de cookies de Laravel para poder leerla. GTM se carga con independencia del consentimiento; las etiquetas de Google respetan el estado de Consent Mode, que el banner actualiza al consentir y el middleware restaura en cada página.

### Ayuda

El módulo trae sus guías para el centro de ayuda del core (`resources/knowledge/es/`, core ≥ 3.35), cada una visible solo para quien puede hacer lo que explica.

- **Panel** (categoría «Configuración del sitio»): «Cookies y consentimiento: cómo funcionan» (la de entrada, para quien tenga cualquiera de los permisos del módulo o `settings.manage`), categorías de cookies (`cookie_categories.view_any`), las cookies y los scripts de una categoría (`cookie_categories.update`), los ajustes del banner (`settings.manage`) y los consentimientos (`cookie_consents.view_any`).
- **Sitio** (categoría «Cuenta»): elegir qué cookies aceptas y cambiar tu elección, para cualquier cuenta. No hacen falta capacidades: el aviso sale a todo el mundo.

El «?» de las páginas del panel abre su guía (`HasKnowledgeGuideAction`): las de categorías, la de consentimientos y la de ajustes del banner. En la web, la ventana de preferencias lleva un `HelpLink` a la guía de elegir cookies; al pulsarlo se cierra la ventana, porque el layout persistente mantiene el banner entre páginas y taparía la guía. `KnowledgeGuidesTest` pasa el lint de la base de conocimiento en el CI.

## Configuración

Los ajustes se editan en **Configuración → Banner de cookies** (permiso `settings.manage`) y se guardan en la tabla `settings` con el prefijo `cookie-consent.`. El seeder crea los valores iniciales al habilitar el módulo; `config/settings.php` solo da el valor que muestra el formulario para un ajuste que nunca se ha guardado. Los textos del banner (título, descripción y botones) no están en ese archivo: salen de las traducciones del módulo en el idioma del sitio (`BannerTextDefaults`), y un texto ya guardado nunca se toca.

### Apariencia

| Opción | Descripción | Valor inicial |
|--------|-------------|---------------|
| `banner_position` | Posición del banner | `bottom` |
| `banner_layout` | Diseño del banner | `bar` |
| `banner_theme` | Tema del banner | `auto` |
| `primary_color` | Color principal (tema personalizado) | `#D97706` |
| `secondary_color` | Color secundario (tema personalizado) | `#57534E` |
| `background_color` | Color de fondo (tema personalizado) | `#FFFFFF` |
| `text_color` | Color del texto (tema personalizado) | `#1C1917` |

### Textos

| Opción | Descripción | Valor inicial |
|--------|-------------|---------------|
| `banner_title` | Título del banner | `Utilizamos cookies` |
| `banner_description` | Descripción del banner | `Este sitio usa las cookies necesarias para funcionar. Si hay otras, solo se guardan si las aceptas.` |
| `accept_all_text` | Texto del botón aceptar | `Aceptar todas` |
| `reject_all_text` | Texto del botón rechazar | `Rechazar todas` |
| `settings_text` | Texto del botón configurar | `Configurar` |
| `save_settings_text` | Texto del botón guardar | `Guardar preferencias` |
| `privacy_policy_link_text` | Texto del enlace de privacidad | `Política de privacidad` |
| `privacy_policy_url` | Ruta del sitio (`/...`) o dirección `http(s)` de la política de privacidad. El enlace no sale mientras sea una página legal del sitio sin publicar | `/politica-de-privacidad` |

Un sitio que tenga guardado, palabra por palabra, el texto de fábrica de una versión anterior de `banner_description` muestra el de ahora. Lo guardado no se cambia, y un texto propio se respeta siempre.

El resto de etiquetas del modal de preferencias («Obligatoria», «Ver cookies», las cabeceras de la lista de cookies, «Cancelar» y el nombre accesible del botón de cerrar) llegan en los mismos textos del banner desde `lang/es/cookie_consent.php` (`frontend.*`) y no se editan en el panel.

### Comportamiento

| Opción | Descripción | Valor inicial |
|--------|-------------|---------------|
| `show_reject_all` | Mostrar el botón de rechazar todas | `true` |
| `show_settings_button` | Mostrar el botón de configurar | `true` |
| `consent_validity_days` | Días de validez del consentimiento (1-365) | `365` |
| `reconsent_on_change` | Volver a pedir el consentimiento cuando cambia la configuración | `true` |

### Integraciones

| Opción | Descripción | Valor inicial |
|--------|-------------|---------------|
| `gtm_enabled` | Habilitar Google Tag Manager | `false` |
| `gtm_container_id` | ID del contenedor GTM | vacío |
| `consent_mode_enabled` | Habilitar Google Consent Mode v2 | `true` |

`config_version` no se edita: sube sola al crear o editar categorías y al crear, editar o eliminar cookies o scripts.

## Enums de referencia

### BannerPosition

| Valor | Descripción |
|-------|-------------|
| `bottom` | Inferior |
| `top` | Superior |
| `bottom_left` | Inferior izquierda |
| `bottom_right` | Inferior derecha |
| `center` | Centro |

### BannerLayout

| Valor | Descripción |
|-------|-------------|
| `bar` | Barra |
| `box` | Caja |
| `modal` | Modal |

### BannerTheme

| Valor | Descripción |
|-------|-------------|
| `auto` | Automático: sigue el modo claro u oscuro de la web |
| `light` | Claro, también con la web en modo oscuro |
| `dark` | Oscuro, también con la web en modo claro |
| `custom` | Personalizado |

«Claro» y «Oscuro» no guardan colores propios: el banner y la ventana de ajustes llevan `data-color-scheme` y el core les da los colores del sitio en ese modo, con la paleta elegida en el panel (core ≥ 3.67).

### CookieType

| Valor | Descripción |
|-------|-------------|
| `first_party` | Primera parte |
| `third_party` | Tercera parte |

### ConsentMethod

| Valor | Descripción |
|-------|-------------|
| `banner` | Banner |
| `settings_page` | Página de ajustes |
| `api` | API |

### ConsentModeKey (Google Consent Mode v2)

| Valor | Descripción |
|-------|-------------|
| `ad_storage` | Almacenamiento de anuncios |
| `ad_user_data` | Datos de usuario para anuncios |
| `ad_personalization` | Personalización de anuncios |
| `analytics_storage` | Almacenamiento analítico |
| `functionality_storage` | Almacenamiento funcional |
| `personalization_storage` | Almacenamiento de personalización |
| `security_storage` | Almacenamiento de seguridad (concedido por defecto) |

## Permisos

| Permiso | Descripción | Roles por defecto |
|---------|-------------|-------------------|
| `cookie_categories.view_any` | Ver categorías de cookies | `editor` |
| `cookie_categories.create` | Crear categorías de cookies | — |
| `cookie_categories.update` | Editar categorías de cookies | — |
| `cookie_categories.delete` | Eliminar categorías de cookies | — |
| `cookie_consents.view_any` | Ver consentimientos y el widget de estadísticas | — |
| `cookie_consents.export` | Exportar a CSV los consentimientos de la lista (sin hash de IP, user agent ni correo); hace falta también `cookie_consents.view_any` | — |

Los administradores tienen todos los permisos. La página **Banner de cookies** usa el permiso del core `settings.manage`.

## Eventos de dominio

| Evento | Cuándo se dispara |
|--------|-------------------|
| `ConsentGranted` | Al registrar el primer consentimiento de un visitante |
| `ConsentUpdated` | Al registrar un nuevo consentimiento de un visitante que ya tenía uno, aunque no cambie sus preferencias (por ejemplo, al rechazar categorías que había aceptado o al volver a consentir tras un cambio de configuración) |
| `CookieConfigurationChanged` | Al crear o editar categorías y al crear, editar o eliminar cookies o scripts (sube la versión de configuración) |

## Analítica de uso

El módulo declara tres eventos de uso para la analítica del sitio (core ≥ 3.106.0). Solo llevan valores cerrados, tramos o sí/no: nunca el identificador del visitante, el hash de IP, el navegador, la cuenta ni los slugs de las categorías. Con la analítica apagada, o con «No rastrear», no se envía nada.

| Evento | Origen | Propiedades | Cuándo |
|--------|--------|-------------|--------|
| `cookie-consent.choice.made` | Servidor | `choice`, `categories_bucket`, `first`, `surface` | Al guardar una elección, después de guardarla y de lanzar su evento de dominio. Una elección rechazada no cuenta |
| `cookie-consent.preferences.opened` | Navegador | `via`: `banner`, `floating`, `link` o `anchor` | Al abrir la ventana de preferencias: botón del aviso, botón flotante, enlace a las preferencias o ancla `#preferencias-cookies` |
| `cookie-consent.banner.shown` | Navegador | ninguna | Una vez por pestaña, cuando el aviso se muestra de verdad. Se marca antes de enviar: en una página que no se mide, o con «No rastrear», no se cuenta más tarde en esa pestaña. Si el navegador no deja recordarlo (`sessionStorage`), no se envía |

`choice` se calcula en el servidor con las categorías opcionales que el aviso ofrece (las no obligatorias): ninguna aceptada es `reject_all`, todas es `accept_all` y cualquier otra combinación es `custom`. Sin categorías opcionales, la elección es siempre `reject_all`. `categories_bucket` es el número de categorías opcionales aceptadas en tramos (`0`, `1`, `2-5`, `6-20`, `21+`) y `first` distingue la primera elección (`true`) de una modificación (`false`). `surface` dice dónde se eligió: `banner` (botones del aviso), `preferences` (ventana de preferencias) u `other`; el navegador lo envía en el campo opcional `surface` de `POST /consentimiento-cookies/consentir` y cualquier otro valor se cuenta como `other`.

## Categorías por defecto

El seeder crea estas categorías del sistema:

| Categoría | Slug | Obligatoria | Claves de Consent Mode |
|-----------|------|-------------|------------------------|
| Cookies necesarias | `necessary` | Sí | `security_storage`, `functionality_storage` |
| Cookies de preferencias | `preferences` | No | `personalization_storage` |
| Cookies analíticas | `analytics` | No | `analytics_storage` |
| Cookies de marketing | `marketing` | No | `ad_storage`, `ad_user_data`, `ad_personalization` |

## Estructura

```
cookie-consent/
├── config/
│   ├── module.php              # Configuración del módulo
│   └── settings.php            # Valores por defecto del formulario del banner
├── database/
│   ├── migrations/             # Migraciones
│   └── seeders/                # Categorías por defecto y ajustes iniciales
├── lang/
│   └── es/                     # Traducciones
├── resources/
│   ├── css/                    # Estilos del banner
│   └── js/
│       ├── components/         # CookieBanner, CookieSettingsModal
│       ├── types/              # Tipos TypeScript
│       └── utils/              # consent-manager
├── routes/
│   └── web.php                 # Rutas del banner
├── src/
│   ├── Application/            # DTOs e interfaces de servicios
│   ├── Domain/                 # Entidades, enums, eventos, excepciones, repositorios, objetos de valor
│   ├── Filament/               # Recursos, página de ajustes y widget
│   ├── Http/                   # Controlador, middleware y form request
│   ├── Infrastructure/         # Modelos, repositorios Eloquent y servicios
│   ├── Listeners/              # Listeners de eventos
│   └── Policies/               # Políticas de autorización
├── tests/
│   ├── Unit/
│   ├── Integration/
│   ├── Feature/
│   └── js/                     # Specs de Vitest de los componentes
└── module.json                 # Manifiesto del módulo
```

## Tests

Desde `src/` (o dentro del contenedor `guildforge_app`):

```bash
vendor/bin/phpunit -c modules/cookie-consent/phpunit.xml
vendor/bin/phpunit -c modules/cookie-consent/phpunit.xml --testsuite=Unit
```

Los componentes Vue se prueban con el Vitest del core (`vitest.config.ts`, specs en `tests/js/`), desde `src/modules/cookie-consent` en el contenedor de Node:

```bash
../../node_modules/.bin/vitest run
```

`php artisan test` no ejecuta los tests de los módulos.

## Publicar una versión

1. Sube `version` en `module.json`.
2. Crea y empuja la etiqueta `vX.Y.Z` (debe coincidir con `version`).
3. El workflow `release.yml` ejecuta los tests contra el core (`main`, o la variable `GUILDFORGE_HOST_REF`), compila los assets y publica `cookie-consent-X.Y.Z.zip` con su `.sha256` en la release.

## Licencia

Propietario - GuildForge
