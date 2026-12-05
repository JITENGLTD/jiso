<?php
declare(strict_types=1);

namespace App\Core;

/** Lets a controller bypass the JSON envelope (HTML pages, file downloads). */
final class RawResponse
{
    public function __construct(
        public string $body = '',
        public int $status = 200,
        public array $headers = [],
        /** @var callable|null */
        public $streamer = null
    ) {
    }

    public static function html(string $html, int $status = 200, array $headers = []): self
    {
        return new self($html, $status, $headers + ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function json(mixed $data, int $status = 200, array $headers = []): self
    {
        return new self(
            (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $status,
            $headers + ['Content-Type' => 'application/json; charset=utf-8']
        );
    }
}
