# Spec: Reserva rápida por WhatsApp en /linktree

**Estado:** en desarrollo
**Código:** `src/pages/linktree.astro`, `src/features/linktree/linktree.js`, `src/features/linktree/whatsappBooking.ts`
**Docs relacionadas:** [booking.spec.md](booking.spec.md) (reserva con pago, no cambia)

## Propósito
Desde el link-in-bio, el huésped pide una habitación en un formulario corto y lo envía como mensaje de WhatsApp a recepción. No consulta disponibilidad ni crea hold: recepción confirma a mano.

## Requisitos funcionales (EARS)
- RF-01: CUANDO el huésped pulsa «Reserve» en una fila de habitación o «Reserve on WhatsApp» en la barra rápida, EL SISTEMA DEBE abrir un diálogo con la habitación preseleccionada (o «Any available») y las fechas de hoy a mañana.
- RF-02: SIEMPRE el formulario pide habitación, entrada, salida, adultos (≥1), niños (≥0), nombre y teléfono obligatorios, y correo opcional.
- RF-03: CUANDO la salida no es posterior a la entrada, o la entrada es anterior a hoy, EL SISTEMA DEBE bloquear el envío con un mensaje de validación nativo.
- RF-04: CUANDO adultos + niños supera la capacidad de la habitación elegida, EL SISTEMA DEBE bloquear el envío e indicar la capacidad.
- RF-05: CUANDO el formulario es válido y se envía, EL SISTEMA DEBE abrir `wa.me/<whatsappNumber de settings.json>` con un mensaje que contiene todos los datos ingresados y el número de noches.
- RF-06: SIEMPRE sin JavaScript, los enlaces conservan su destino original (`/book/`).

## Requisitos no funcionales
- Los datos no se guardan ni se envían a ningún servidor propio; solo viajan en el enlace de WhatsApp que el huésped abre.
- El número sale de `src/content/settings/settings.json` (sin literales).
- La página es solo en inglés, como el resto de `/linktree`.

## Verificación
- `tests/Unit/linktree-whatsapp.test.ts` (`npm run test:unit`): mensaje, noches y codificación del enlace.
