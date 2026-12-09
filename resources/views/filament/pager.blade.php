@php($calls = $getRecord()->pagerCalls()->current()->with('user')->get())
@php($ringing = $calls->whereNull('error')->pluck('user.name'))
@php($failed = $calls->whereNotNull('error'))
<div role="alert" style="border-left:4px solid #dc2626;background:rgb(220 38 38 / .1);padding:.5rem .75rem;border-radius:.5rem;font-size:.875rem">
    <strong>Nobody is on this yet.</strong>
    {{ $ringing->isNotEmpty() ? 'Ringing '.$ringing->join(', ', ' and ').'.' : 'No phone is ringing.' }}
    Press "I'm on it" to stop the ringing.
    @foreach ($failed as $call)
        <div>{{ $call->user->name }}'s phone couldn't be rung. {{ $call->error }}</div>
    @endforeach
</div>
