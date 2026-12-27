<?php

declare(strict_types=1);

namespace MysqlShim;

/**
 * Geometries that are stored and read back, and nothing else: a column keeps the text of each one, such as
 * "POINT(-16.25 28.46)", with "SRID=4326;" before it when it has a reference system.
 *
 * What compares or measures them (ST_Intersects(), ST_Buffer(), ST_Distance() and the rest) does not exist, and
 * fails like any function that is not known. A wrong answer would be worse.
 */
final class Geometry
{
    /** The kinds of geometry, with the number and the name that MySQL gives them, and what is inside each one. */
    private const KINDS = [
        'POINT' => [1, null], 'LINESTRING' => [2, null], 'POLYGON' => [3, null],
        'MULTIPOINT' => [4, 'POINT'], 'MULTILINESTRING' => [5, 'LINESTRING'], 'MULTIPOLYGON' => [6, 'POLYGON'],
        'GEOMETRYCOLLECTION' => [7, null],
    ];

    private const NUMBER = '[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?';

    public static function register(\PDO $pdo): void
    {
        foreach (['ST_GeomFromText', 'ST_GeometryFromText'] as $name) {
            Functions::define($pdo, $name, self::fromText(...), -1);
        }
        foreach (['Point', 'LineString', 'Polygon'] as $kind) {
            Functions::define($pdo, 'ST_' . $kind . 'FromText', static function (?string $text, mixed $srid = 0) use ($kind): ?string {
                $value = self::fromText($text, $srid);

                return $value === null || self::kind($value) === strtoupper($kind) ? $value : throw self::invalid();
            }, -1);
        }
        $read = [
            'ST_AsBinary' => self::toBinary(...), 'ST_AsWKB' => self::toBinary(...),
            'ST_AsText' => static fn (string $value): string => self::split($value)[1], 'ST_AsWKT' => static fn (string $value): string => self::split($value)[1],
            'ST_GeometryType' => self::kind(...),
            'ST_SRID' => static fn (string $value): string => (string) self::split($value)[0],
            'ST_X' => static fn (string $value): float => self::coordinates($value)[0],
            'ST_Y' => static fn (string $value): float => self::coordinates($value)[1],
        ];
        foreach ($read as $name => $function) {
            Functions::define($pdo, $name, static fn (?string $value): string|float|null => $value === null ? null : $function($value), 1);
        }
    }

    /** The text that is stored for a geometry in WKT, written like MySQL does. */
    private static function fromText(?string $text, mixed $srid = 0): ?string
    {
        if ($text === null || $srid === null) {
            return null;
        }
        $at = 0;
        $value = self::write(self::read($text, $at));
        if (trim(substr($text, $at)) !== '') {
            throw self::invalid();
        }

        return ((int) $srid === 0 ? '' : 'SRID=' . (int) $srid . ';') . $value;
    }

    /** @return array{string, array} The kind, and its points, or the geometries that it has. */
    private static function read(string $text, int &$at): array
    {
        if (preg_match('~\G\s*(' . implode('|', array_keys(self::KINDS)) . ')\s*(?=\()~i', $text, $match, 0, $at) !== 1) {
            throw self::invalid();
        }
        $at += strlen($match[0]);
        $kind = strtoupper($match[1]);

        return [$kind, match ($kind) {
            'POINT' => self::list($text, $at, self::point(...), 1, 1),
            'LINESTRING' => self::list($text, $at, self::point(...), 2),
            'POLYGON' => self::list($text, $at, self::ring(...)),
            // Each point may have parentheses of its own, or not.
            'MULTIPOINT' => self::list($text, $at, static fn (string $text, int &$at): array => preg_match('~\G\s*\(~', $text, $open, 0, $at) === 1
                ? self::list($text, $at, self::point(...), 1, 1)[0] : self::point($text, $at)),
            'MULTILINESTRING' => self::list($text, $at, static fn (string $text, int &$at): array => self::list($text, $at, self::point(...), 2)),
            'MULTIPOLYGON' => self::list($text, $at, static fn (string $text, int &$at): array => self::list($text, $at, self::ring(...))),
            default => self::list($text, $at, self::read(...)),
        }];
    }

    /**
     * What there is between two parentheses, with commas.
     *
     * @param callable(string, int): array $item
     */
    private static function list(string $text, int &$at, callable $item, int $least = 1, int $most = PHP_INT_MAX): array
    {
        $list = [];
        $sign = '(';
        do {
            if (preg_match('~\G\s*' . preg_quote($sign, '~') . '~', $text, $match, 0, $at) !== 1) {
                throw self::invalid();
            }
            $at += strlen($match[0]);
            $list[] = $item($text, $at);
            $sign = ',';
        } while (preg_match('~\G\s*,~', $text, $match, 0, $at) === 1);
        if (count($list) < $least || count($list) > $most || preg_match('~\G\s*\)~', $text, $match, 0, $at) !== 1) {
            throw self::invalid();
        }
        $at += strlen($match[0]);

        return $list;
    }

    /** @return array{float, float} */
    private static function point(string $text, int &$at): array
    {
        if (preg_match('~\G\s*(' . self::NUMBER . ')\s+(' . self::NUMBER . ')~', $text, $match, 0, $at) !== 1) {
            throw self::invalid();
        }
        $at += strlen($match[0]);

        return [(float) $match[1], (float) $match[2]];
    }

    /** A line that ends where it starts. */
    private static function ring(string $text, int &$at): array
    {
        $ring = self::list($text, $at, self::point(...), 4);

        return $ring[0] === $ring[count($ring) - 1] ? $ring : throw self::invalid();
    }

    /** @param array{string, array} $geometry */
    private static function write(array $geometry): string
    {
        [$kind, $parts] = $geometry;
        $point = static fn (array $point): string => Numbers::text($point[0]) . ' ' . Numbers::text($point[1]);
        $line = static fn (array $line): string => '(' . implode(',', array_map($point, $line)) . ')';

        return $kind . '(' . implode(',', array_map(match ($kind) {
            'POINT', 'LINESTRING' => $point,
            'MULTIPOINT' => static fn (array $one): string => $line([$one]),
            'POLYGON', 'MULTILINESTRING' => $line,
            'MULTIPOLYGON' => static fn (array $polygon): string => '(' . implode(',', array_map($line, $polygon)) . ')',
            default => self::write(...),
        }, $parts)) . ')';
    }

    /** @param array{string, array} $geometry */
    private static function binary(array $geometry): string
    {
        [$kind, $parts] = $geometry;
        [$number, $inside] = self::KINDS[$kind];
        $point = static fn (array $point): string => pack('e2', ...$point);
        $line = static fn (array $line): string => pack('V', count($line)) . implode('', array_map($point, $line));

        return "\1" . pack('V', $number) . match (true) {
            $kind === 'POINT' => $point($parts[0]),
            $kind === 'LINESTRING' => $line($parts),
            $kind === 'POLYGON' => pack('V', count($parts)) . implode('', array_map($line, $parts)),
            $inside === 'POINT' => pack('V', count($parts)) . implode('', array_map(static fn (array $one): string => self::binary(['POINT', [$one]]), $parts)),
            $inside !== null => pack('V', count($parts)) . implode('', array_map(static fn (array $one): string => self::binary([$inside, $one]), $parts)),
            default => pack('V', count($parts)) . implode('', array_map(self::binary(...), $parts)),
        };
    }

    private static function toBinary(string $value): string
    {
        $at = 0;

        return self::binary(self::read(self::split($value)[1], $at));
    }

    private static function kind(string $value): string
    {
        $at = 0;
        [$kind] = self::read(self::split($value)[1], $at);

        return $kind === 'GEOMETRYCOLLECTION' ? 'GEOMCOLLECTION' : $kind;
    }

    /** @return array{float, float} */
    private static function coordinates(string $value): array
    {
        $at = 0;
        [$kind, $parts] = self::read(self::split($value)[1], $at);

        return $kind === 'POINT' ? $parts[0] : throw self::invalid();
    }

    /** @return array{int, string} The number of the reference system, and the geometry. */
    private static function split(string $value): array
    {
        return preg_match('~^SRID=(\d+);(.*)$~Ds', $value, $match) === 1 ? [(int) $match[1], $match[2]] : [0, $value];
    }

    /** What the PDO of SQLite throws, because it may come in the middle of the rows. */
    private static function invalid(): \PDOException
    {
        return new \PDOException('Invalid GIS data provided to function.');
    }
}
