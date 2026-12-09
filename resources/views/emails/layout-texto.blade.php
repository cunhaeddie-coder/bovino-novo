{{-- Molde em texto puro. Use {!! !!} nos links: com {{ }} o "&" vira "&amp;" e o link quebra. Seções: conteudo e motivo. --}}
Bovino

@yield('conteudo')

@yield('motivo')


Este é um e-mail automático do Bovino. Respostas não são lidas.@if (config('bovino.email.suporte')) Dúvidas: {!! config('bovino.email.suporte') !!}.@endif
