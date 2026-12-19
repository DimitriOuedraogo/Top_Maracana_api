@php($l = $letter)
{!! $l['title'] !!}

@if ($l['name'])
Salut {!! $l['name'] !!},

@endif
@foreach ($l['lines'] as $line)
{!! $line !!}
@endforeach
@if ($l['code'])

    {!! $l['code'] !!}
@endif
@if ($l['details'])

@foreach ($l['details'] as $label => $value)
{!! $label !!} : {!! $value !!}
@endforeach
@endif
@if ($l['action'])

{!! $l['action']['label'] !!} : {!! $l['action']['url'] !!}
@endif

L'équipe Top Maracana
@if ($l['footer'])

--
{!! $l['footer'] !!}
@endif
