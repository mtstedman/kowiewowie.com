<?php

declare(strict_types=1);

namespace Wowie\Api\Http;

final class Response
{
    /**
     * @param array<string, mixed>|list<mixed>|null $payload
     * @param array<string, string|list<string>> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly ?array $payload = null,
        public readonly array $headers = [],
    ) {
    }

    /** @param array<string, mixed>|list<mixed> $payload */
    public static function json(array $payload, int $status = 200, array $headers = []): self
    {
        return new self($status, $payload, $headers);
    }

    public static function empty(int $status = 204, array $headers = []): self
    {
        return new self($status, null, $headers);
    }

    public function withHeaders(array $headers): self
    {
        return new self($this->status, $this->payload, [...$this->headers, ...$headers]);
    }

    public function send(): never
    {
        http_response_code($this->status);
        $cacheControl = false;
        foreach ($this->headers as $name => $value) {
            foreach ((array) $value as $line) {
                header("{$name}: {$line}", strcasecmp($name, 'Set-Cookie') !== 0);
            }
            $cacheControl = $cacheControl || strcasecmp($name, 'Cache-Control') === 0;
        }

        if ($this->payload !== null) {
            header('Content-Type: application/json; charset=utf-8');
            if (!$cacheControl) {
                header('Cache-Control: no-store');
            }
            echo json_encode($this->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        exit;
    }
}
