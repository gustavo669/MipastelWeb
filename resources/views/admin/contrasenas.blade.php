@extends('layouts.app')

@section('titulo', 'Contraseñas')

@section('contenido')
<div class="container pb-5" style="max-width: 1000px;">
  <div class="tarjeta">
    <h4 class="titulo mb-2">Contraseñas</h4>
    <p class="text-muted mb-0">Escribe una nueva contraseña para cualquier cuenta. Debe tener al menos 12 caracteres.</p>
  </div>

  <div id="mensajeContrasena" aria-live="polite"></div>

  <div class="tarjeta">
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0">
        <thead>
          <tr><th>Nombre</th><th>Correo</th><th>Rol</th><th>Sucursal</th><th>Acción</th></tr>
        </thead>
        <tbody>
          @forelse ($usuarios as $usuario)
          <tr>
            <td>{{ $usuario->name }}</td>
            <td>{{ $usuario->email }}</td>
            <td>{{ $usuario->rol === 'admin' ? 'Administrador' : 'Sucursal' }}</td>
            <td>{{ $usuario->sucursal?->nombre ?? '—' }}</td>
            <td>
              <button class="btn btn-sm btn-outline-primary" type="button"
                data-cambiar="{{ $usuario->id }}"
                data-email="{{ $usuario->email }}"
                data-propia="{{ $usuario->id === auth()->id() ? '1' : '0' }}">
                Cambiar contraseña
              </button>
            </td>
          </tr>
          @empty
          <tr><td colspan="5" class="text-center text-muted">No hay usuarios registrados.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </div>
</div>

<div class="modal fade" id="modalContrasena" tabindex="-1" aria-labelledby="tituloModalContrasena" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
      <form id="formContrasena">
        <div class="modal-header">
          <h5 class="modal-title" id="tituloModalContrasena">Cambiar contraseña</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
        </div>
        <div class="modal-body">
          <p id="cuentaContrasena" class="text-muted"></p>
          <input type="hidden" id="idUsuarioContrasena">
          <div class="mb-3">
            <label class="form-label" for="nuevaContrasena">Nueva contraseña</label>
            <input id="nuevaContrasena" name="password" type="password" class="form-control"
              minlength="12" autocomplete="new-password" required>
          </div>
          <div class="mb-3">
            <label class="form-label" for="confirmarContrasena">Confirmar nueva contraseña</label>
            <input id="confirmarContrasena" name="password_confirmation" type="password" class="form-control"
              minlength="12" autocomplete="new-password" required>
          </div>
          <div id="campoClaveActual" class="mb-3 d-none">
            <label class="form-label" for="claveActual">Contraseña actual</label>
            <input id="claveActual" name="current_password" type="password" class="form-control"
              autocomplete="current-password">
          </div>
          <div class="form-check mb-3">
            <input id="mostrarContrasenas" type="checkbox" class="form-check-input">
            <label class="form-check-label" for="mostrarContrasenas">Mostrar contraseñas</label>
          </div>
          <div id="errorContrasena" class="alert alert-danger d-none mb-0" role="alert"></div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
          <button type="submit" class="btn btn-success">Guardar contraseña</button>
        </div>
      </form>
    </div>
  </div>
</div>
@endsection

@push('scripts')
<script>
const CSRF = document.querySelector('meta[name="csrf-token"]').content;
const mensaje = document.getElementById('mensajeContrasena');
const formulario = document.getElementById('formContrasena');
const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('modalContrasena'));
const campoClaveActual = document.getElementById('campoClaveActual');
const claveActual = document.getElementById('claveActual');
const errorContrasena = document.getElementById('errorContrasena');
const mostrarContrasenas = document.getElementById('mostrarContrasenas');
const camposContrasena = [
  document.getElementById('nuevaContrasena'),
  document.getElementById('confirmarContrasena'),
  claveActual,
];

mostrarContrasenas.addEventListener('change', () => {
  camposContrasena.forEach((campo) => {
    campo.type = mostrarContrasenas.checked ? 'text' : 'password';
  });
});

document.querySelectorAll('[data-cambiar]').forEach((boton) => {
  boton.addEventListener('click', () => {
    formulario.reset();
    mostrarContrasenas.checked = false;
    camposContrasena.forEach((campo) => { campo.type = 'password'; });
    errorContrasena.textContent = '';
    errorContrasena.classList.add('d-none');
    document.getElementById('idUsuarioContrasena').value = boton.dataset.cambiar;
    document.getElementById('cuentaContrasena').textContent = boton.dataset.email;
    const esPropia = boton.dataset.propia === '1';
    campoClaveActual.classList.toggle('d-none', !esPropia);
    claveActual.required = esPropia;
    modal.show();
  });
});

formulario.addEventListener('submit', async (evento) => {
  evento.preventDefault();
  errorContrasena.textContent = '';
  errorContrasena.classList.add('d-none');
  const datos = Object.fromEntries(new FormData(formulario).entries());
  const usuarioId = document.getElementById('idUsuarioContrasena').value;

  try {
    const respuesta = await fetch('/admin/contrasenas/' + usuarioId, {
      method: 'PUT',
      headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': CSRF },
      body: JSON.stringify(datos),
    });
    const resultado = await respuesta.json();

    if (!respuesta.ok) {
      errorContrasena.textContent = resultado.errors
        ? Object.values(resultado.errors).flat().join(' ')
        : (resultado.message || 'No se pudo cambiar la contraseña.');
      errorContrasena.classList.remove('d-none');
      return;
    }

    modal.hide();
    formulario.reset();
    const alerta = document.createElement('div');
    alerta.className = 'alert alert-success';
    alerta.textContent = resultado.message;

    if (resultado.sesion_cerrada) {
      const enlace = document.createElement('a');
      enlace.className = 'btn btn-sm btn-outline-primary ms-2';
      enlace.href = '/login';
      enlace.textContent = 'Iniciar sesión nuevamente';
      alerta.appendChild(enlace);
    }

    mensaje.replaceChildren(alerta);
  } catch (error) {
    errorContrasena.textContent = 'No se pudo contactar al servidor. Revisa la conexión e inténtalo de nuevo.';
    errorContrasena.classList.remove('d-none');
  }
});
</script>
@endpush
