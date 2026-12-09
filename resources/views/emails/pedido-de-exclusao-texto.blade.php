@extends('emails.layout-texto')

@section('conteudo')
@foreach ($paragrafos as $paragrafo)
{!! $paragrafo !!}

@endforeach
@endsection

@section('motivo')
@endsection
