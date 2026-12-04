@if ($lines === null)
    <p style="font-size: 0.875rem; color: var(--gray-500);">KadiApi could not be reached. Close and try again.</p>
@elseif ($lines === [])
    <p style="font-size: 0.875rem; color: var(--gray-500);">No status changes.</p>
@else
    <ul style="display: flex; flex-direction: column; gap: 0.5rem; font-size: 0.875rem;">
        @foreach ($lines as $line)
            <li>{{ $line }}</li>
        @endforeach
    </ul>
@endif
