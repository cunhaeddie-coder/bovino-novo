@extends('emails.layout')

@section('conteudo')
    @foreach ($paragrafos as $paragrafo)
        <p style="margin:0 0 14px">{{ $paragrafo }}</p>
    @endforeach
    <p style="margin:22px 0">
        <a href="{{ $linkEntrar }}" style="display:inline-block;background:#2f5d34;color:#ffffff;text-decoration:none;font-weight:700;padding:12px 22px;border-radius:10px">Entrar</a>
        <a href="{{ $linkSenha }}" style="display:inline-block;background:#ffffff;color:#2f5d34;text-decoration:none;font-weight:700;padding:11px 21px;border:1px solid #2f5d34;border-radius:10px;margin-left:8px">Esqueci minha senha</a>
    </p>
    <p style="margin:0;font-size:12px;color:#5a6a5c;word-break:break-all">Se os botões não abrirem, copie o endereço no navegador:<br>Entrar: {{ $linkEntrar }}<br>Esqueci minha senha: {{ $linkSenha }}</p>
@endsection

@section('motivo')
    {{ $motivo }}
@endsection
