<div class="modal fade" id="modalAbono" tabindex="-1" aria-labelledby="modalAbonoTitulo" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content" id="formAbono">
      <div class="modal-header">
        <h5 class="modal-title" id="modalAbonoTitulo">Registrar abono</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
      </div>
      <div class="modal-body">
        <label class="form-label" for="montoAbono">Monto recibido hoy (Q)</label>
        <input type="number" class="form-control form-control-lg" id="montoAbono" min="0.01" step="0.01" inputmode="decimal" required>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-danger me-auto" id="btnDescartarAbono" hidden>Descartar intento</button>
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
        <button type="submit" class="btn btn-success" id="btnGuardarAbono">Registrar abono</button>
      </div>
    </form>
  </div>
</div>

@push('scripts')
<script>
const CLAVE_ABONOS_PENDIENTES = 'mipastel:abonos-pendientes';
const CLAVE_ABONOS_ANTERIORES = 'mipastel:abonos-pendientes';
const VIGENCIA_ABONO_MS = 24 * 60 * 60 * 1000;
let pedidoAbonoActual = null;
let enviandoAbono = false;
let abonosExpirados = new Set();

function leerAbonosPendientes() {
  const ahora = Date.now();
  let guardados = localStorage.getItem(CLAVE_ABONOS_PENDIENTES);
  const pendientes = guardados ? JSON.parse(guardados) : {};
  if (guardados === null) {
    const anteriores = sessionStorage.getItem(CLAVE_ABONOS_ANTERIORES);
    if (anteriores) {
      const pendientesAnteriores = JSON.parse(anteriores);
      Object.entries(pendientesAnteriores).forEach(([pedidoId, pendiente]) => {
        if (!pendientes[pedidoId]) {
          pendientes[pedidoId] = {
            ...pendiente,
            expiresAt: pendiente.expiresAt || ahora + VIGENCIA_ABONO_MS,
          };
        }
      });
      guardarAbonosPendientes(pendientes);
      sessionStorage.removeItem(CLAVE_ABONOS_ANTERIORES);
    }
  }

  abonosExpirados = new Set();
  Object.keys(pendientes).forEach((pedidoId) => {
    if (!pendientes[pedidoId].expiresAt || pendientes[pedidoId].expiresAt <= ahora) {
      delete pendientes[pedidoId];
      abonosExpirados.add(pedidoId);
    }
  });
  if (abonosExpirados.size) guardarAbonosPendientes(pendientes);
  return pendientes;
}

function guardarAbonosPendientes(pendientes) {
  localStorage.setItem(CLAVE_ABONOS_PENDIENTES, JSON.stringify(pendientes));
}

function confirmarNuevoAbonoTrasExpiracion(pedidoId) {
  if (!abonosExpirados.has(pedidoId)) return true;
  const confirmado = confirm('El intento anterior venció después de 24 horas. Antes de registrar otro abono, revisa la lista de pagos para confirmar si llegó. ¿Ya la revisaste?');
  if (confirmado) {
    abonosExpirados.delete(pedidoId);
    document.getElementById('montoAbono').readOnly = false;
    document.getElementById('btnDescartarAbono').hidden = true;
  }
  return confirmado;
}

function nuevoIdempotencyKey() {
  if (crypto.randomUUID) return crypto.randomUUID();
  const bytes = crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
  return hex.slice(0, 8) + '-' + hex.slice(8, 12) + '-' + hex.slice(12, 16) + '-' +
    hex.slice(16, 20) + '-' + hex.slice(20);
}

function registrarAbono(id) {
  if (enviandoAbono) return;
  pedidoAbonoActual = String(id);
  let pendientes;
  try {
    pendientes = leerAbonosPendientes();
  } catch (error) {
    alert('No se pudieron leer los pagos pendientes guardados en este dispositivo.');
    return;
  }
  if (!confirmarNuevoAbonoTrasExpiracion(pedidoAbonoActual)) return;
  const pendiente = pendientes[pedidoAbonoActual];
  const monto = document.getElementById('montoAbono');
  monto.value = pendiente ? pendiente.monto : '';
  monto.readOnly = Boolean(pendiente);
  document.getElementById('btnDescartarAbono').hidden = !pendiente;
  bootstrap.Modal.getOrCreateInstance(document.getElementById('modalAbono')).show();
}

document.getElementById('btnDescartarAbono').addEventListener('click', () => {
  if (!pedidoAbonoActual || enviandoAbono) return;
  if (!confirm('Descartar este intento elimina su identificador. Si el servidor ya recibió el pago, un nuevo abono podría duplicarlo. Revisa primero la lista de pagos. ¿Quieres continuar?')) return;

  try {
    const pendientes = leerAbonosPendientes();
    delete pendientes[pedidoAbonoActual];
    guardarAbonosPendientes(pendientes);
  } catch (error) {
    alert('No se pudo descartar el intento guardado. Conserva el mismo monto y vuelve a intentarlo.');
    return;
  }

  document.getElementById('montoAbono').readOnly = false;
  document.getElementById('btnDescartarAbono').hidden = true;
});

document.getElementById('formAbono').addEventListener('submit', async (event) => {
  event.preventDefault();
  if (enviandoAbono) return;

  const formulario = event.currentTarget;
  const monto = document.getElementById('montoAbono');
  if (!pedidoAbonoActual || !formulario.reportValidity()) return;

  const pedidoId = pedidoAbonoActual;
  let pendientes;
  try {
    pendientes = leerAbonosPendientes();
  } catch (error) {
    alert('No se pudieron leer los pagos pendientes guardados en este dispositivo.');
    return;
  }
  if (!confirmarNuevoAbonoTrasExpiracion(pedidoId)) return;
  let pendiente = pendientes[pedidoId];
  if (!pendiente) {
    try {
      pendiente = { key: nuevoIdempotencyKey(), monto: monto.value, expiresAt: Date.now() + VIGENCIA_ABONO_MS };
    } catch (error) {
      alert('Este dispositivo no pudo generar un identificador seguro para el pago. Actualiza el navegador e inténtalo de nuevo.');
      return;
    }
    pendientes[pedidoId] = pendiente;
    try {
      guardarAbonosPendientes(pendientes);
    } catch (error) {
      alert('No se pudo guardar el identificador del pago en este dispositivo. Inténtalo de nuevo.');
      return;
    }
    monto.readOnly = true;
    document.getElementById('btnDescartarAbono').hidden = false;
  }

  const boton = document.getElementById('btnGuardarAbono');
  enviandoAbono = true;
  boton.disabled = true;
  boton.textContent = 'Enviando...';
  monto.disabled = true;

  try {
    let respuesta;
    try {
      respuesta = await api('POST', URL_TIPO.c + '/' + pedidoId + '/pagos', {
        monto: pendiente.monto,
        idempotency_key: pendiente.key,
      });
    } catch (error) {
      alert('No se pudo confirmar el abono por un problema de conexión. Vuelve a intentarlo; se conservará el mismo identificador para evitar duplicados.');
      return;
    }

    if (respuesta.sessionExpired) return;
    if (!respuesta.ok) {
      if (respuesta.status === 422) {
        delete pendientes[pedidoId];
        try {
          guardarAbonosPendientes(pendientes);
          monto.readOnly = false;
          document.getElementById('btnDescartarAbono').hidden = true;
        } catch (error) {
          alert('El servidor rechazó el abono, pero no se pudo borrar su identificador guardado. No cambies el monto; vuelve a intentarlo con la misma clave.');
        }
      }
      alert(mensajeDeError(respuesta.data));
      return;
    }

    delete pendientes[pedidoId];
    try {
      guardarAbonosPendientes(pendientes);
    } catch (error) {
      alert('El abono fue registrado. No se pudo borrar el identificador guardado; si vuelves a intentarlo, se reutilizará para evitar duplicarlo.');
    }
    if (pedidoAbonoActual === pedidoId) {
      bootstrap.Modal.getOrCreateInstance(document.getElementById('modalAbono')).hide();
    }
    document.getElementById('btnDescartarAbono').hidden = true;
    try {
      await window.actualizarDespuesDeAbono();
    } catch (error) {
      alert('El abono fue registrado, pero no se pudo actualizar la lista. Actualiza la pantalla para ver el saldo.');
    }
  } finally {
    enviandoAbono = false;
    boton.disabled = false;
    boton.textContent = 'Registrar abono';
    monto.disabled = false;
  }
});
</script>
@endpush
