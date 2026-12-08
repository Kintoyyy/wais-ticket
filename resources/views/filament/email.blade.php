<div style="font-size:.875rem;display:grid;gap:.75rem;overflow-wrap:anywhere">
    <div style="opacity:.7">{{ trim($email->from_name.' <'.$email->from_email.'>') }} · {{ $email->created_at->timezone(config('app.display_timezone'))->format('M j, Y g:i A') }}</div>
    @if ($email->ticket)<div>On ticket {{ $email->ticket->number }}</div>@endif
    <div style="white-space:pre-line">{{ $email->body }}</div>
    @if ($email->files)<div style="opacity:.7">Files: {{ implode(', ', $email->files) }}</div>@endif
</div>
