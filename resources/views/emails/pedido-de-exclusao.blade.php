@extends('emails.layout')

@section('conteudo')
    @foreach ($paragrafos as $paragrafo)
        <p style="margin:0 0 14px;white-space:pre-line">{{ $paragrafo }}</p>
    @endforeach
@endsection

@section('motivo')
@endsection
