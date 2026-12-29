<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * Geometries that are stored and read back, and nothing else. A column keeps the bytes that MySQL keeps, so that a
 * dump can go from one to the other: the number of the reference system in four bytes, and the geometry in WKB.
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

    /**
     * MySQL reads and writes the latitude first in this reference system, and stores the longitude first.
     * ponytail: it does the same with some 480 more, which nobody has asked for. Add their numbers here.
     */
    private const LATITUDE_FIRST = 4326;

    private const NUMBER = '[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?';

    public static function register(\PDO $pdo): void
    {
        foreach (['ST_GeomFromText', 'ST_GeometryFromText'] as $name) {
            Functions::define($pdo, $name, self::fromText(...), -1);
        }
        foreach (['Point', 'LineString', 'Polygon'] as $kind) {
            Functions::define($pdo, 'ST_' . $kind . 'FromText', static function (?string $text, mixed $srid = 0, ?string $options = '') use ($kind): ?string {
                $value = self::fromText($text, $srid, $options);

                return $value === null || self::kind($value) === strtoupper($kind) ? $value : throw self::invalid();
            }, -1);
        }
        $read = [
            'ST_AsBinary' => self::toBinary(...), 'ST_AsWKB' => self::toBinary(...),
            'ST_AsText' => static fn (string $value): string => self::write(self::stored($value)), 'ST_AsWKT' => static fn (string $value): string => self::write(self::stored($value)),
            'ST_GeometryType' => self::kind(...),
            'ST_SRID' => static fn (string $value): string => (string) self::number($value, 0),
            'ST_X' => static fn (string $value): float => self::coordinates($value)[0],
            'ST_Y' => static fn (string $value): float => self::coordinates($value)[1],
        ];
        foreach ($read as $name => $function) {
            Functions::define($pdo, $name, static fn (?string $value): string|float|null => $value === null ? null : $function($value), 1);
        }
    }

    /** What is stored for a geometry in WKT. */
    private static function fromText(?string $text, mixed $srid = 0, ?string $options = ''): ?string
    {
        if ($text === null || $srid === null || $options === null) {
            return null;
        }
        $at = 0;
        $geometry = self::read($text, $at);
        if (trim(substr($text, $at)) !== '') {
            throw self::invalid();
        }

        return pack('V', (int) $srid) . self::binary((int) $srid === self::LATITUDE_FIRST && stripos($options, 'long-lat') === false ? self::swapped($geometry) : $geometry);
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
        return self::binary(self::stored($value));
    }

    private static function kind(string $value): string
    {
        [$kind] = self::stored($value);

        return $kind === 'GEOMETRYCOLLECTION' ? 'GEOMCOLLECTION' : $kind;
    }

    /** @return array{float, float} */
    private static function coordinates(string $value): array
    {
        [$kind, $parts] = self::stored($value);

        return $kind === 'POINT' ? $parts[0] : throw self::invalid();
    }

    /** @return array{string, array} The geometry in a stored value, like read() gives it. */
    private static function stored(string $value): array
    {
        $at = 4;
        $geometry = self::parse($value, $at);
        if ($at !== strlen($value)) {
            throw self::invalid();
        }

        return self::number($value, 0) === self::LATITUDE_FIRST ? self::swapped($geometry) : $geometry;
    }

    /** @return array{string, array} */
    private static function parse(string $value, int &$at): array
    {
        $kind = array_keys(self::KINDS)[self::number($value, $at + 1) - 1] ?? null;
        if ($kind === null || $value[$at] !== "\1") {
            throw self::invalid();
        }
        $at += 5;
        $point = static function () use ($value, &$at): array {
            $numbers = unpack('e2', substr(str_pad($value, $at + 16), $at, 16));
            $at += 16;

            return array_values($numbers);
        };
        $list = static function (callable $item) use ($value, &$at): array {
            $list = [];
            for ($left = self::number($value, $at), $at += 4; $left > 0; --$left) {
                if ($at >= strlen($value)) {
                    throw self::invalid();
                }
                $list[] = $item();
            }

            return $list;
        };
        $inside = static function () use ($value, &$at): array {
            return self::parse($value, $at);
        };

        return [$kind, match ($kind) {
            'POINT' => [$point()],
            'LINESTRING' => $list($point),
            'POLYGON' => $list(static fn (): array => $list($point)),
            'MULTIPOINT' => $list(static fn (): array => $inside()[1][0]),
            'MULTILINESTRING', 'MULTIPOLYGON' => $list(static fn (): array => $inside()[1]),
            default => $list($inside),
        }];
    }

    /** The number in four bytes of a stored value. */
    private static function number(string $value, int $at): int
    {
        return strlen($value) >= $at + 4 ? unpack('V', $value, $at)[1] : throw self::invalid();
    }

    /** The same geometry, or a part of one, with the two coordinates of each point in the other order. */
    private static function swapped(array $part): array
    {
        return is_float($part[0] ?? null) ? [$part[1], $part[0]] : array_map(static fn (mixed $inside): mixed => is_array($inside) ? self::swapped($inside) : $inside, $part);
    }

    /** What the PDO of SQLite throws, because it may come in the middle of the rows. */
    private static function invalid(): \PDOException
    {
        return new \PDOException('Invalid GIS data provided to function.');
    }
}
