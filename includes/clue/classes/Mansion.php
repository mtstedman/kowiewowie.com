<?php

declare(strict_types=1);

namespace Wowie\Api\Clue;

final class Mansion
{
    private const ROWS = 25;
    private const COLUMNS = 24;

    /** @var array<string, array{code: string, top: int, bottom: int, left: int, right: int}> */
    private const ROOM_AREAS = [
        'kitchen' => ['code' => 'K', 'top' => 20, 'bottom' => 24, 'left' => 18, 'right' => 23],
        'ballroom' => ['code' => 'B', 'top' => 19, 'bottom' => 24, 'left' => 8, 'right' => 15],
        'conservatory' => ['code' => 'C', 'top' => 21, 'bottom' => 24, 'left' => 0, 'right' => 5],
        'dining_room' => ['code' => 'D', 'top' => 8, 'bottom' => 14, 'left' => 18, 'right' => 23],
        'billiard_room' => ['code' => 'I', 'top' => 15, 'bottom' => 19, 'left' => 0, 'right' => 5],
        'library' => ['code' => 'L', 'top' => 8, 'bottom' => 12, 'left' => 0, 'right' => 5],
        'lounge' => ['code' => 'O', 'top' => 0, 'bottom' => 4, 'left' => 18, 'right' => 23],
        'hall' => ['code' => 'H', 'top' => 0, 'bottom' => 5, 'left' => 9, 'right' => 14],
        'study' => ['code' => 'S', 'top' => 0, 'bottom' => 4, 'left' => 0, 'right' => 5],
    ];

    /** @var list<array{room: string, square: string, side: string}> */
    private const DOORS = [
        ['room' => 'study', 'square' => 'r5c4', 'side' => 'top'],
        ['room' => 'hall', 'square' => 'r6c10', 'side' => 'top'],
        ['room' => 'hall', 'square' => 'r6c12', 'side' => 'top'],
        ['room' => 'hall', 'square' => 'r6c14', 'side' => 'top'],
        ['room' => 'lounge', 'square' => 'r5c19', 'side' => 'top'],
        ['room' => 'library', 'square' => 'r9c6', 'side' => 'left'],
        ['room' => 'library', 'square' => 'r13c3', 'side' => 'top'],
        ['room' => 'billiard_room', 'square' => 'r16c6', 'side' => 'left'],
        ['room' => 'billiard_room', 'square' => 'r20c3', 'side' => 'top'],
        ['room' => 'dining_room', 'square' => 'r10c17', 'side' => 'right'],
        ['room' => 'dining_room', 'square' => 'r15c20', 'side' => 'top'],
        ['room' => 'conservatory', 'square' => 'r20c2', 'side' => 'bottom'],
        ['room' => 'ballroom', 'square' => 'r18c9', 'side' => 'bottom'],
        ['room' => 'ballroom', 'square' => 'r18c14', 'side' => 'bottom'],
        ['room' => 'ballroom', 'square' => 'r21c7', 'side' => 'right'],
        ['room' => 'ballroom', 'square' => 'r21c16', 'side' => 'left'],
        ['room' => 'kitchen', 'square' => 'r19c20', 'side' => 'bottom'],
    ];

    /** @var array<string, string> */
    private const STARTS = [
        'scarlett' => 'r0c7',
        'mustard' => 'r7c23',
        'white' => 'r17c23',
        'green' => 'r24c17',
        'peacock' => 'r24c6',
        'plum' => 'r7c0',
    ];

    /** @return array{rows: int, columns: int, grid: list<string>, rooms: list<array{id: string, label: string, code: string, passage: ?string}>, doors: list<array{room: string, square: string, side: string}>, starts: array<string, string>, suspects: list<array{id: string, label: string}>, weapons: list<array{id: string, label: string}>} */
    public static function definition(): array
    {
        $rooms = [];
        foreach (Room::cases() as $room) {
            $rooms[] = [
                'id' => $room->id(),
                'label' => $room->label(),
                'code' => self::ROOM_AREAS[$room->value]['code'],
                'passage' => $room->secretPassage()?->value,
            ];
        }

        return [
            'rows' => self::ROWS,
            'columns' => self::COLUMNS,
            'grid' => self::grid(),
            'rooms' => $rooms,
            'doors' => self::DOORS,
            'starts' => self::STARTS,
            'suspects' => array_map(
                static fn (Suspect $suspect): array => ['id' => $suspect->id(), 'label' => $suspect->label()],
                Suspect::cases(),
            ),
            'weapons' => array_map(
                static fn (Weapon $weapon): array => ['id' => $weapon->id(), 'label' => $weapon->label()],
                Weapon::cases(),
            ),
        ];
    }

    public static function startSquare(Suspect $suspect): string
    {
        return self::STARTS[$suspect->value];
    }

    /**
     * @param list<string> $blockedSquares
     * @return list<string>
     */
    public static function destinations(string $from, int $steps, array $blockedSquares): array
    {
        if ($steps <= 0 || !self::isLocation($from)) {
            return [];
        }

        $blocked = [];
        foreach ($blockedSquares as $square) {
            if (is_string($square) && $square !== $from) {
                $blocked[$square] = true;
            }
        }

        $queue = [[$from, 0]];
        $head = 0;
        $visited = [$from => true];
        $destinations = [];

        while (isset($queue[$head])) {
            [$location, $distance] = $queue[$head++];
            if ($distance >= $steps) {
                continue;
            }

            foreach (self::neighbours($location, $blocked) as $destination) {
                if (isset($visited[$destination])) {
                    continue;
                }

                $visited[$destination] = true;
                $destinations[] = $destination;
                if (Room::tryFrom($destination) === null) {
                    $queue[] = [$destination, $distance + 1];
                }
            }
        }

        return $destinations;
    }

    public static function doorRoom(string $square): ?Room
    {
        foreach (self::DOORS as $door) {
            if ($door['square'] === $square) {
                return Room::from($door['room']);
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function grid(): array
    {
        $grid = array_fill(0, self::ROWS, array_fill(0, self::COLUMNS, '.'));

        foreach (self::ROOM_AREAS as $area) {
            for ($row = $area['top']; $row <= $area['bottom']; $row++) {
                for ($column = $area['left']; $column <= $area['right']; $column++) {
                    $grid[$row][$column] = $area['code'];
                }
            }
        }

        for ($row = 9; $row <= 15; $row++) {
            for ($column = 9; $column <= 14; $column++) {
                $grid[$row][$column] = '#';
            }
        }

        return array_map(static fn (array $row): string => implode('', $row), $grid);
    }

    /**
     * @param array<string, true> $blocked
     * @return list<string>
     */
    private static function neighbours(string $location, array $blocked): array
    {
        $room = Room::tryFrom($location);
        if ($room !== null) {
            $exits = [];
            foreach (self::DOORS as $door) {
                if ($door['room'] === $room->value && !isset($blocked[$door['square']])) {
                    $exits[] = $door['square'];
                }
            }
            return $exits;
        }

        $coordinates = self::squareCoordinates($location);
        if ($coordinates === null) {
            return [];
        }

        [$row, $column] = $coordinates;
        $neighbours = [];
        foreach ([[-1, 0], [0, 1], [1, 0], [0, -1]] as [$rowDelta, $columnDelta]) {
            $nextRow = $row + $rowDelta;
            $nextColumn = $column + $columnDelta;
            if (!self::isHallway($nextRow, $nextColumn)) {
                continue;
            }
            $square = self::square($nextRow, $nextColumn);
            if (!isset($blocked[$square])) {
                $neighbours[] = $square;
            }
        }

        $doorRoom = self::doorRoom($location);
        if ($doorRoom !== null) {
            $neighbours[] = $doorRoom->value;
        }

        return $neighbours;
    }

    private static function isLocation(string $location): bool
    {
        if (Room::tryFrom($location) !== null) {
            return true;
        }

        $coordinates = self::squareCoordinates($location);
        return $coordinates !== null && self::isHallway($coordinates[0], $coordinates[1]);
    }

    /** @return array{0: int, 1: int}|null */
    private static function squareCoordinates(string $square): ?array
    {
        if (preg_match('/^r(\d+)c(\d+)$/', $square, $matches) !== 1) {
            return null;
        }

        return [(int) $matches[1], (int) $matches[2]];
    }

    private static function isHallway(int $row, int $column): bool
    {
        if ($row < 0 || $row >= self::ROWS || $column < 0 || $column >= self::COLUMNS) {
            return false;
        }

        return self::grid()[$row][$column] === '.';
    }

    private static function square(int $row, int $column): string
    {
        return 'r' . $row . 'c' . $column;
    }
}
