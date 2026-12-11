{{-- vars: $action, $label (default Delete), $confirm, $class (default btn danger outline small) --}}
<form method="POST" action="{{ $action }}" class="inline" data-confirm="{{ $confirm ?? 'Delete this item?' }}">
  @csrf @method('DELETE')
  <button type="submit" class="{{ $class ?? 'btn danger outline small' }}">{{ $label ?? 'Delete' }}</button>
</form>
