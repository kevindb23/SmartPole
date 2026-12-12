{{-- vars: $action, $label (default Delete), $confirm, $class (default btn danger small) --}}
<form method="POST" action="{{ $action }}" class="inline" data-confirm="{{ $confirm ?? 'Delete this item?' }}">
  @csrf @method('DELETE')
  <button type="submit" class="{{ $class ?? 'btn danger small' }}"><x-icon name="trash"/>{{ $label ?? 'Delete' }}</button>
</form>
