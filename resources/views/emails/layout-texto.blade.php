{{-- Molde em texto puro. Use {!! !!} nos links: com {{ }} o "&" vira "&amp;" e o link quebra. Seções: conteudo e motivo. --}}
Bovino

@yield('conteudo')

@yield('motivo')
@if (config('bovino.email.suporte'))

Dúvidas? Escreva para {!! config('bovino.email.suporte') !!}.
@endif
