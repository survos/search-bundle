<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Adapter\EdgeSearch;

use Survos\SearchBundle\Adapter\AdapterFactoryInterface;
use Survos\SearchBundle\Adapter\AdapterInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** `edge-search://[token@]host[:port]`, or `edge-search+https://` for TLS. */
final readonly class EdgeSearchFactory implements AdapterFactoryInterface
{
    public function __construct(private ?HttpClientInterface $httpClient = null)
    {
    }

    public function support(string $dsn): bool
    {
        return str_starts_with($dsn, 'edge-search://') || str_starts_with($dsn, 'edge-search+https://');
    }

    public function createAdapter(string $dsn): AdapterInterface
    {
        $parts = parse_url($dsn);
        if (!is_array($parts) || !isset($parts['host'])) {
            // The DSN may hold a token, so it is not repeated here.
            throw new \InvalidArgumentException('Invalid edge-search DSN: expected edge-search://[token@]host[:port].');
        }
        $tls = 'edge-search+https' === ($parts['scheme'] ?? '');
        $url = sprintf('%s://%s:%d', $tls ? 'https' : 'http', $parts['host'], $parts['port'] ?? ($tls ? 443 : 7801));

        return new EdgeSearchAdapter($this->httpClient ?? HttpClient::create(), $url, rawurldecode($parts['user'] ?? ''));
    }
}
