<?php

namespace App\Services;

/** The stand-in on the practice copy: it takes every quantity and calls nobody, so the whole way can be tried without a marketplace. */
class StockSenderPractice implements StockSender
{
    public function send(int $shop, array $rows): array { return array_fill_keys(array_column($rows, 'id'), null); }

    public function read(int $shop, array $listings): ?array { return null; }
}
