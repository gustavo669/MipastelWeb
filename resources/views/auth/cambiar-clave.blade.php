@extends('layouts.app')

@section('titulo', 'Cambiar mi contraseña')

@section('contenido')
<div class="container pb-5" style="max-width: 620px;">
  <div class="tarjeta">
    <h4 class="titulo mb-2">Cambiar mi contraseña</h4>
    @if (session('aviso'))
    <div class="alert alert-warning">{{ session('aviso') }}</div>
    @endif
    @if ($errors->any())
    <div class="alert alert-danger">{{ $errors->first() }}</div>
    @endif
    <p class="text-muted">Usa una contraseña personal de al menos 12 caracteres.</p>
    <form method="POST" action="{{ route('clave.update') }}">
      @csrf
      @method('PUT')
      <div class="mb-3">
        <label class="form-label" for="current_password">Contraseña actual o temporal</label>
        <input id="current_password" name="current_password" type="password" class="form-control" autocomplete="current-password" required>
      </div>
      <div class="mb-3">
        <label class="form-label" for="password">Nueva contraseña</label>
        <input id="password" name="password" type="password" class="form-control" autocomplete="new-password" minlength="12" required>
      </div>
      <div class="mb-3">
        <label class="form-label" for="password_confirmation">Confirmar nueva contraseña</label>
        <input id="password_confirmation" name="password_confirmation" type="password" class="form-control" autocomplete="new-password" minlength="12" required>
      </div>
      <button type="submit" class="btn btn-success w-100">Guardar contraseña</button>
    </form>
  </div>
</div>
@endsection
