<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

class TrustProxies extends Middleware
{
    /**
     * The trusted proxies for this application.
     *
     * Trust all proxies: production runs behind Hostinger's CDN/anti-bot
     * layer (hcdn), whose forwarding IP we don't control, so the app must
     * rely on its X-Forwarded-* headers to detect HTTPS correctly.
     *
     * @var array<int, string>|string|null
     */
    protected $proxies = '*';

    /**
     * The headers that should be used to detect proxies.
     *
     * Só o X-Forwarded-Proto: é o que o Laravel precisa para saber que o
     * visitante chegou por HTTPS atrás da CDN da Hostinger (cookies seguros
     * de sessão e de "lembrar de mim", URLs https).
     *
     * Ficam de fora, de propósito, porque confiamos em qualquer proxy ('*'):
     * - X-Forwarded-For: deixaria o cliente forjar $request->ip() e burlar o
     *   limite de tentativas do login. A CDN já entrega o IP real em REMOTE_ADDR.
     * - X-Forwarded-Host / X-Forwarded-Port: deixariam o cliente trocar o
     *   domínio/porta dos links que o sistema gera (e envenenar páginas que a
     *   CDN guarda em cache). O Host original já chega intacto pela CDN.
     *
     * @var int
     */
    protected $headers = Request::HEADER_X_FORWARDED_PROTO;
}
