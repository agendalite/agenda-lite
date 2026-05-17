# Agenda Lite Free (v1.0.0)

Agenda Lite es un plugin de reservas para WordPress diseñado para gestionar servicios, profesionales, disponibilidad y reservas online desde una interfaz clara, moderna y eficiente. Incluye páginas públicas de reserva, panel administrativo, gestión de clientes, exportaciones y herramientas de seguridad antiabuso para operar con mayor control.

## Funcionalidades principales de Agenda Lite Free
- Reservas ilimitadas para operar sin límites de agenda.
- Servicios ilimitados para ofrecer todas tus atenciones o tipos de cita.
- Profesionales ilimitados para equipos pequeños o grandes.
- Frontend completo para captar reservas desde tu web (flujo claro y rápido).
- Página pública de servicios + ficha individual por servicio (listas para publicar).
- Buscador, filtros y orden para que el cliente encuentre rápido.
- Calendario administrativo general (para administradores).
- Calendario individual por profesional.
- Gestión de citas: ver, editar, cancelar y reagendar desde el panel.
- Historial de reservas (administrador y profesional).
- Historial de clientes.
- Popup de historial con reservas clickeables al calendario/backoffice.
- Exportación CSV: reservas, clientes y analítica.
- Panel de analíticas para seguimiento comercial.
- Pagos manuales mediante transferencias y pago presencial.
- Seguridad antiabuso: límites por período, verificación por código y bloqueos.
- Integraciones de marketing: GA / GTM / Google Ads / Meta Pixel.
- Protección antispam con reCAPTCHA.
- SEO-friendly para páginas de servicios.
- Personalización de colores.
- Widgets/bloques compatibles con Gutenberg, Elementor y WPBakery (editor estable).
- Optimizado para móvil y escritorio.

## Novedades recientes (campos personalizados e impuestos)
- Personalización de etiqueta visible para campos base obligatorios del sistema (Nombre, Apellido, Email, Teléfono) sin romper su lógica interna.
- Nuevos elementos visuales en formularios: título de sección, subtítulo, separador y texto descriptivo.
- Reglas condicionales en campos personalizados con configuración más clara por etiqueta visible.
- Reordenamiento drag & drop con guardado automático en el constructor de campos.
- Sistema de impuestos configurable (activar/desactivar, nombre, tasa, precio con/sin impuesto, desglose).
- Desglose de cobro consistente entre frontend, correos y recibos (subtotal, impuesto, total).
- Mejoras de presentación de precios e indicadores de impuesto en la ficha del servicio.

## Actualización de moneda y recibos
- Monedas soportadas en Free: ARS, BRL, CLP, COP, EUR, MXN, PEN, USD y UYU.
- Ajustes de compatibilidad para que nuevas instalaciones inicialicen la moneda sin errores fatales.
- Recibos y correos distinguen correctamente entre **Total servicio** y **A pagar ahora**, incluyendo anticipos por porcentaje o monto fijo.

## Requisitos mínimos
- WordPress 6.0 o superior.
- PHP 7.4 o superior.

## Instalación
1. Sube la carpeta `agenda-lite` a `/wp-content/plugins/`.
2. Activa el plugin desde la sección Plugins en WordPress.
3. Accede a `Agenda Lite → Ajustes` y configura moneda, zona horaria y preferencias base.
4. Crea tus servicios, asigna profesionales y publica tus páginas, widgets o shortcodes.

## Servicios externos opcionales
Agenda Lite solo se conecta con servicios externos si el administrador los habilita manualmente desde el apartado de integraciones.

Servicios compatibles:
- reCAPTCHA v3
- Google Tag Manager
- Google Analytics
- Google Ads
- Meta Pixel

El detalle de endpoints y datos enviados se encuentra en `readme.txt` → **Servicios externos**.

## Librerías de terceros
El plugin incluye recursos locales dentro de `/assets/vendor`. Consulta `THIRD-PARTY-NOTICES.txt` para revisar el detalle correspondiente.

## Licencia
GPL-2.0-or-later. Consulta el archivo `LICENSE`.
