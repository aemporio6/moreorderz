<?php

namespace App\Services;

/** What every marketplace connection must be able to do for StockSend. Only the quantity – never price, title or picture. */
interface StockSender
{
    /** @param array<int,array{id:int,listing:int,sku:?string,item_id:?string,qty:int}> $rows  @return array<int,?string> send id => null when taken, else the marketplace's own words. Throws when the marketplace cannot be reached at all. */
    public function send(int $shop, array $rows): array;

    /** The quantities the marketplace shows now: listing id => quantity (null = this marketplace cannot be asked). */
    public function read(int $shop, array $listings): ?array;
}
