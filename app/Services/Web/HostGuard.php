<?php

namespace App\Services\Web;

use Closure;

/**
 * Refuses URLs that point into the local machine or network (P-011): the server
 * fetches whatever URL a user enters, so it must not reach containers, routers, etc.
 */
class HostGuard
{
    /** @param  (Closure(string): list<string>)|null  $resolve  host => IPv4 addresses (replaced in tests) */
    public function __construct(private readonly ?Closure $resolve = null) {}

    /** @throws WebPageException */
    public function assertPublic(string $url): void
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $addresses = $this->resolve ? ($this->resolve)($host) : (gethostbynamel($host) ?: []);

        if ($addresses === []) {
            throw new WebPageException('サイトが見つかりませんでした。URL を確認してください。');
        }

        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new WebPageException('ローカルや社内ネットワークのページは、安全のため取得しません。本文を貼り付けると取り込めます。', needsPaste: true);
            }
        }
    }
}
