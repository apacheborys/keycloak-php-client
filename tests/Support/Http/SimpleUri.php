<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakPhpClient\Tests\Support\Http;

use Psr\Http\Message\UriInterface;

final class SimpleUri implements UriInterface
{
    /**
     * @var array{
     *     scheme: string,
     *     user: string,
     *     pass: string,
     *     host: string,
     *     port: int|null,
     *     path: string,
     *     query: string,
     *     fragment: string
     * }
     */
    private array $parts;

    public function __construct(string $uri)
    {
        $parsed = parse_url($uri);
        if ($parsed === false) {
            $parsed = [];
        }

        $this->parts = [
            'scheme' => $parsed['scheme'] ?? '',
            'user' => $parsed['user'] ?? '',
            'pass' => $parsed['pass'] ?? '',
            'host' => $parsed['host'] ?? '',
            'port' => $parsed['port'] ?? null,
            'path' => $parsed['path'] ?? '',
            'query' => $parsed['query'] ?? '',
            'fragment' => $parsed['fragment'] ?? '',
        ];
    }

    public function getScheme(): string
    {
        return $this->parts['scheme'];
    }

    public function getAuthority(): string
    {
        $authority = $this->parts['host'];

        if ($this->parts['user'] !== '') {
            $authority = $this->getUserInfo() . '@' . $authority;
        }

        if ($this->parts['port'] !== null) {
            $authority .= ':' . $this->parts['port'];
        }

        return $authority;
    }

    public function getUserInfo(): string
    {
        if ($this->parts['user'] === '') {
            return '';
        }

        if ($this->parts['pass'] === '') {
            return $this->parts['user'];
        }

        return $this->parts['user'] . ':' . $this->parts['pass'];
    }

    public function getHost(): string
    {
        return $this->parts['host'];
    }

    public function getPort(): ?int
    {
        return $this->parts['port'];
    }

    public function getPath(): string
    {
        return $this->parts['path'];
    }

    public function getQuery(): string
    {
        return $this->parts['query'];
    }

    public function getFragment(): string
    {
        return $this->parts['fragment'];
    }

    public function withScheme(string $scheme): UriInterface
    {
        $clone = clone $this;
        $clone->parts['scheme'] = strtolower($scheme);

        return $clone;
    }

    public function withUserInfo(string $user, ?string $password = null): UriInterface
    {
        $clone = clone $this;
        $clone->parts['user'] = $user;
        $clone->parts['pass'] = $password ?? '';

        return $clone;
    }

    public function withHost(string $host): UriInterface
    {
        $clone = clone $this;
        $clone->parts['host'] = strtolower($host);

        return $clone;
    }

    public function withPort(?int $port): UriInterface
    {
        $clone = clone $this;
        $clone->parts['port'] = $port;

        return $clone;
    }

    public function withPath(string $path): UriInterface
    {
        $clone = clone $this;
        $clone->parts['path'] = $path;

        return $clone;
    }

    public function withQuery(string $query): UriInterface
    {
        $clone = clone $this;
        $clone->parts['query'] = ltrim($query, '?');

        return $clone;
    }

    public function withFragment(string $fragment): UriInterface
    {
        $clone = clone $this;
        $clone->parts['fragment'] = ltrim($fragment, '#');

        return $clone;
    }

    public function __toString(): string
    {
        $uri = '';
        if ($this->parts['scheme'] !== '') {
            $uri .= $this->parts['scheme'] . '://';
        }

        $authority = $this->getAuthority();
        if ($authority !== '') {
            $uri .= $authority;
        }

        $uri .= $this->parts['path'];

        if ($this->parts['query'] !== '') {
            $uri .= '?' . $this->parts['query'];
        }

        if ($this->parts['fragment'] !== '') {
            $uri .= '#' . $this->parts['fragment'];
        }

        return $uri;
    }
}
