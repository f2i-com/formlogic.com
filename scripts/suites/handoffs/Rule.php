<?php
declare(strict_types=1);
namespace App\Handoff;

use DomainException;
use PDO;

/** Validation shared by the approved, versioned guest rule set. */
abstract class Rule
{
    public const GROUPS=[
        'Time'=>['C026','C356','C388','C389','C402'],
        'Learning'=>['C218','C220'],
        'Finance'=>['C036','C127','C168','C440'],
        'Transfers'=>['C145','C165'],
        'Custody'=>['C088','C285','C434','C444'],
        'Staffing'=>['C282','C442','C447'],
    ];

    public static function group(string $id): string
    {
        foreach (self::GROUPS as $name=>$ids) if (in_array($id,$ids,true)) return $name;
        throw new DomainException('Unknown handoff');
    }

    protected static function ok(bool $condition): void
    {
        if (!$condition) throw new DomainException('Evidence unavailable or no longer current');
    }

    protected static function one(PDO $db,string $sql,array $args=[]): array
    {
        $q=$db->prepare($sql);
        $q->execute($args);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        self::ok($row!==false && $q->fetch()===false);
        return $row;
    }

    protected static function keys(array $input,array $expected): void
    {
        self::ok(count($input)===count($expected) && !array_diff($expected,array_keys($input)));
    }

    protected static function ref(mixed $value): string
    {
        self::ok(is_string($value) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D',$value)===1);
        return $value;
    }

    protected static function day(mixed $value): string
    {
        self::ok(is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$m)===1
            && checkdate((int)$m[2],(int)$m[3],(int)$m[1]));
        return $value;
    }

    protected static function instant(mixed $value): string
    {
        self::ok(is_string($value) && preg_match('/^(.{10})T([01]\d|2[0-3]):[0-5]\d:[0-5]\dZ$/D',$value,$m)===1);
        self::day(substr($value,0,10));
        return $value;
    }

    protected static function positive(mixed $value): int
    {
        self::ok(is_int($value) && $value>0 && $value<=2147483647);
        return $value;
    }

    abstract public static function source(string $route,PDO $db,string $key,array $input): array;
    abstract public static function target(string $route,PDO $db,string $key,array $facts,array $match): array;
}
