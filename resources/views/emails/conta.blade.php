@extends('emails.layout')

@section('conteudo')
    @foreach ($paragrafos as $paragrafo)
        <p style="margin:0 0 14px">{{ $paragrafo }}</p>
    @endforeach
    @if ($link)
        <p style="margin:22px 0">
            <a href="{{ $link }}" style="display:inline-block;background:#2f5d34;color:#ffffff;text-decoration:none;font-weight:700;padding:12px 22px;border-radius:10px">{{ $botao ?: 'Abrir' }}</a>
        </p>
        <p style="margin:0;font-size:12px;color:#5a6a5c;word-break:break-all">Se o botão não abrir, copie este endereço no navegador:<br>{{ $link }}</p>
    @endif
@endsection

@section('motivo')
    {{ $motivo }}
@endsection
