@extends('emails.layout-texto')

@section('conteudo')
@foreach ($paragrafos as $paragrafo)
{!! $paragrafo !!}

@endforeach
@if ($link)
{!! $botao ?: 'Abrir' !!}: {!! $link !!}
@endif
@endsection

@section('motivo')
{!! $motivo !!}
@endsection
