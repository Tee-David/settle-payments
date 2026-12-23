<?php

namespace App\Ledger;

use InvalidArgumentException;

/**
 * One side of a journal: an amount debited or credited to one account.
 */
final readonly class Line
{
    private function __construct(
        public Account $account,
        public int $debit,
        public int $credit,
    ) {}

    public static function debit(Account $account, int $amount): self
    {
        self::guard($amount);

        return new self($account, $amount, 0);
    }

    public static function credit(Account $account, int $amount): self
    {
        self::guard($amount);

        return new self($account, 0, $amount);
    }

    private static function guard(int $amount): void
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('A ledger line must move a positive amount.');
        }
    }
}
