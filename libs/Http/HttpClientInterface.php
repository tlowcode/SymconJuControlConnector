<?php

declare(strict_types=1);

namespace JuControl\Http;

interface HttpClientInterface
{
    /**
     * @throws HttpException
     */
    public function send(HttpRequest $request): HttpResponse;
}
