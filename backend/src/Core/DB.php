<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;

/** PostgreSQL access. One app connection per request; a separate read-only login for AI queries. */
final class DB
{
    private static ?PDO $pdo = null;
    private static ?PDO $ro = null;

    public static function pdo(): PDO
    {
        return self::$pdo ??= self::connect(env('DB_USER', 'amman'), env('DB_PASSWORD', ''));
    }

    /** Read-only login for the agent's "ask anything" queries (falls back to the app login in read-only mode). */
    public static function readOnly(): PDO
    {
        if (self::$ro) return self::$ro;
        $user = env('DB_AI_RO_USER');
        self::$ro = $user ? self::connect($user, env('DB_AI_RO_PASSWORD', '')) : self::connect(env('DB_USER', 'amman'), env('DB_PASSWORD', ''));
        self::$ro->exec("SET default_transaction_read_only = on; SET statement_timeout = '5s'");
        return self::$ro;
    }

    private static function connect(string $user, string $pass): PDO
    {
        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', env('DB_HOST', 'localhost'), env('DB_PORT', '5432'), env('DB_NAME', 'amman'));
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET TIME ZONE 'Asia/Kolkata'");
        return $pdo;
    }

    public static function all(string $sql, array $params = []): array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        $row = $st->fetch();
        return $row === false ? null : $row;
    }

    public static function value(string $sql, array $params = []): mixed
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        $v = $st->fetchColumn();
        return $v === false ? null : $v;
    }

    public static function exec(string $sql, array $params = []): int
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        return $st->rowCount();
    }

    /** INSERT ... RETURNING id */
    /** Insert a row; returns its id. Pass $returnsId = false for tables keyed by something else (e.g. a token). */
    public static function insert(string $table, array $row, bool $returnsId = true): int
    {
        $cols = array_keys($row);
        $sql = sprintf('INSERT INTO %s (%s) VALUES (%s)%s', $table, implode(',', $cols), implode(',', array_fill(0, count($cols), '?')), $returnsId ? ' RETURNING id' : '');
        $st = self::pdo()->prepare($sql);
        $st->execute(array_map([self::class, 'param'], array_values($row)));
        return $returnsId ? (int)$st->fetchColumn() : 0;
    }

    public static function update(string $table, int $id, array $row): int
    {
        if (!$row) return 0;
        $sets = implode(',', array_map(fn($c) => "$c = ?", array_keys($row)));
        return self::exec("UPDATE $table SET $sets WHERE id = ?", [...array_map([self::class, 'param'], array_values($row)), $id]);
    }

    private static function param(mixed $v): mixed
    {
        if (is_bool($v)) return $v ? 't' : 'f';
        if (is_array($v)) return json_encode($v, JSON_UNESCAPED_UNICODE);
        return $v;
    }

    /** Postgres array literal for bigint[] / text[] params. */
    public static function arr(array $values): string
    {
        return '{' . implode(',', array_map(fn($v) => is_numeric($v) ? (string)$v : '"' . str_replace('"', '\"', (string)$v) . '"', $values)) . '}';
    }

    /** A Postgres text[] value as read back ("{a,b}") to a PHP list. For simple values such as emails and keys. */
    public static function arrOut(?string $pg): array
    {
        $pg = trim((string)$pg, '{}');
        return $pg === '' ? [] : array_map(fn($v) => trim($v, '"'), explode(',', $pg));
    }

    public static function tx(callable $fn): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) return $fn(); // already inside one: the outer transaction commits or rolls back
        $pdo->beginTransaction();
        try {
            $out = $fn();
            $pdo->commit();
            Mailer::flushDeferred();
            return $out;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            Mailer::clearDeferred();
            throw $e;
        }
    }

    /** Turns database guard errors into plain messages the owner understands. */
    public static function friendly(PDOException $e): ?string
    {
        $m = $e->getMessage();
        if (str_contains($m, 'stock_never_negative')) return 'Not enough stock: this would take the book stock below zero.';
        if (str_contains($m, 'freight_once_per_lorry_per_deal')) return 'Freight for this lorry is already booked on this deal.';
        if (str_contains($m, 'freight_lr_once')) return 'This lorry receipt is already booked.';
        if (str_contains($m, 'VOUCHER_NOT_BALANCED')) return 'Voucher debit and credit do not match.';
        if (str_contains($m, 'documents_same_file')) return 'This document was already uploaded.';
        if (($e->errorInfo[0] ?? '') === '23505') return 'A record with the same details already exists.';
        return null;
    }
}
