@extends('layouts.app')

@section('titulo', 'Administrar usuarios')

@section('contenido')
<div class="container pb-5" style="max-width: 1000px;">
  <div class="tarjeta">
    <h4 class="titulo mb-3">Crear usuario</h4>
    <form id="formUsuario" class="row g-3">
      <div class="col-md-4">
        <label class="form-label" for="usuarioNombre">Nombre</label>
        <input id="usuarioNombre" name="name" class="form-control" maxlength="255" required>
      </div>
      <div class="col-md-4">
        <label class="form-label" for="usuarioCorreo">Correo</label>
        <input id="usuarioCorreo" name="email" type="email" class="form-control" maxlength="255" required>
      </div>
      <div class="col-md-2">
        <label class="form-label" for="usuarioRol">Rol</label>
        <select id="usuarioRol" name="rol" class="form-select">
          <option value="sucursal">Sucursal</option>
          <option value="admin">Administrador</option>
        </select>
      </div>
      <div class="col-md-2" id="campoSucursal">
        <label class="form-label" for="usuarioSucursal">Sucursal</label>
        <select id="usuarioSucursal" name="sucursal_id" class="form-select" required>
          @foreach ($sucursales as $sucursal)
          <option value="{{ $sucursal->id }}">{{ $sucursal->nombre }}</option>
          @endforeach
        </select>
      </div>
      <div class="col-12"><button class="btn btn-success" type="submit">Crear y generar contraseña</button></div>
    </form>
    <div id="mensajeUsuario" class="mt-3" aria-live="polite"></div>
  </div>

  <div class="tarjeta">
    <h4 class="titulo mb-3">Usuarios registrados</h4>
    <div class="table-responsive">
      <table class="table table-hover align-middle">
        <thead><tr><th>Nombre</th><th>Correo</th><th>Rol</th><th>Sucursal</th><th>Acciones</th></tr></thead>
        <tbody>
          @foreach ($usuarios as $usuario)
          <tr>
            <td>{{ $usuario->name }}</td>
            <td>{{ $usuario->email }}</td>
            <td>{{ $usuario->rol === 'admin' ? 'Administrador' : 'Sucursal' }}</td>
            <td>{{ $usuario->sucursal?->nombre ?? '—' }}</td>
            <td><button class="btn btn-sm btn-outline-primary" type="button" data-resetear="{{ $usuario->id }}">Restablecer contraseña</button></td>
          </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  </div>
</div>
@endsection

@push('scripts')
<script>
const CSRF = document.querySelector('meta[name="csrf-token"]').content;
const form = document.getElementById('formUsuario');
const rol = document.getElementById('usuarioRol');
const campoSucursal = document.getElementById('campoSucursal');
const mensaje = document.getElementById('mensajeUsuario');

function mostrarCredencial(texto, password) {
  mensaje.innerHTML = '<div class="alert alert-success mb-0"><span class="texto-credencial"></span>' +
    '<br><strong>Contraseña temporal (se muestra una sola vez):</strong> <code></code></div>';
  mensaje.querySelector('.texto-credencial').textContent = texto;
  mensaje.querySelector('code').textContent = password;
}

rol.addEventListener('change', () => {
  const esSucursal = rol.value === 'sucursal';
  campoSucursal.classList.toggle('d-none', !esSucursal);
  document.getElementById('usuarioSucursal').required = esSucursal;
});

form.addEventListener('submit', async (event) => {
  event.preventDefault();
  mensaje.textContent = '';
  const datos = Object.fromEntries(new FormData(form).entries());
  if (datos.rol === 'admin') datos.sucursal_id = null;
  let respuesta;
  let resultado;
  try {
    respuesta = await fetch('/admin/usuarios', {
      method: 'POST',
      headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': CSRF },
      body: JSON.stringify(datos),
    });
    resultado = await respuesta.json();
  } catch (error) {
    mensaje.textContent = 'No se pudo contactar al servidor. Revisa la conexión e inténtalo de nuevo.';
    return;
  }
  if (!respuesta.ok) {
    const errores = resultado.errors ? Object.values(resultado.errors).flat().join(' ') : resultado.message;
    mensaje.innerHTML = '<div class="alert alert-danger mb-0"></div>';
    mensaje.firstElementChild.textContent = errores || 'No se pudo crear el usuario.';
    return;
  }
  mostrarCredencial(resultado.message, resultado.usuario.password_temporal);
  form.reset();
  rol.dispatchEvent(new Event('change'));
});

document.querySelectorAll('[data-resetear]').forEach((boton) => {
  boton.addEventListener('click', async () => {
    if (!confirm('¿Restablecer la contraseña de este usuario?')) return;
    mensaje.textContent = '';
    let respuesta;
    let resultado;
    try {
      respuesta = await fetch('/admin/usuarios/' + boton.dataset.resetear + '/clave', {
        method: 'POST',
        headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
      });
      resultado = await respuesta.json();
    } catch (error) {
      mensaje.textContent = 'No se pudo contactar al servidor. Revisa la conexión e inténtalo de nuevo.';
      return;
    }
    if (!respuesta.ok) {
      mensaje.innerHTML = '<div class="alert alert-danger mb-0"></div>';
      mensaje.firstElementChild.textContent = resultado.message || 'No se pudo restablecer la contraseña.';
      return;
    }
    mostrarCredencial(resultado.message, resultado.password_temporal);
  });
});
</script>
@endpush
