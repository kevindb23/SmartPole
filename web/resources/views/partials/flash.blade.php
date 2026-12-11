@if(session('status'))
  <div class="alert success" role="status">{{ session('status') }}</div>
@endif
@if(session('error'))
  <div class="alert error" role="alert">{{ session('error') }}</div>
@endif
@if(session('warning'))
  <div class="alert warning" role="status">{{ session('warning') }}</div>
@endif
@if($errors->any())
  <div class="alert error" role="alert">
    <strong>Please fix the following:</strong>
    <ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
  </div>
@endif
