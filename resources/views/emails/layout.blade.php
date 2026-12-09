{{-- Molde de todo e-mail do Bovino. CSS inline (cliente de e-mail ignora <style>). Seções: conteudo e motivo. --}}
<!doctype html>
<html lang="pt-BR">
<body style="margin:0;background:#f4f6f4;font-family:Arial,Helvetica,sans-serif;color:#1d2a1f">
<div style="max-width:560px;margin:0 auto;padding:28px 20px">
    <p style="font-weight:700;color:#2f5d34;font-size:18px;margin:0 0 20px">Bovino</p>
    <div style="background:#ffffff;border:1px solid #dde5dd;border-radius:16px;padding:26px 24px;font-size:15px;line-height:1.55">
        @yield('conteudo')
    </div>
    <p style="font-size:12px;line-height:1.5;color:#5a6a5c;margin:18px 0 0">
        @yield('motivo')
    </p>
    {{-- O rodapé da DA11 do site. Sem o endereço do suporte (P5, antes do item 3), sai só a primeira parte. --}}
    <p style="font-size:12px;color:#5a6a5c;margin:6px 0 0">Este é um e-mail automático do Bovino. Respostas não são lidas.@if (config('bovino.email.suporte')) Dúvidas: {{ config('bovino.email.suporte') }}.@endif</p>
</div>
</body>
</html>
