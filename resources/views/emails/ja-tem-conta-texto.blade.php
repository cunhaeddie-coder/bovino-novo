@extends('emails.layout-texto')

@section('conteudo')
@foreach ($paragrafos as $paragrafo)
{!! $paragrafo !!}

@endforeach
Entrar: {!! $linkEntrar !!}
Esqueci minha senha: {!! $linkSenha !!}
@endsection

@section('motivo')
{!! $motivo !!}
@endsection
