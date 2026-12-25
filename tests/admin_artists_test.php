<?php

require_once __DIR__ . '/../api/admin/artists/commands/create_artist.php';
require_once __DIR__ . '/../api/admin/artists/commands/map_artists.php';

class FakeResult
{
    private $rows;
    private $index = 0;

    public function __construct(array $rows)
    {
        $this->rows = array_values($rows);
    }

    public function fetch_assoc()
    {
        if ($this->index >= count($this->rows)) {
            return null;
        }
        return $this->rows[$this->index++];
    }

    public function fetch_all($mode = MYSQLI_ASSOC)
    {
        return $this->rows;
    }

    public function free()
    {
    }
}

class FakeStatement
{
    private $db;
    private $sql;
    private $params = [];
    public $insert_id = 0;
    public $affected_rows = 0;
    private $resultRows = [];

    public function __construct(FakeDb $db, $sql)
    {
        $this->db = $db;
        $this->sql = $sql;
    }

    public function bind_param($types, ...$params)
    {
        $this->params = $params;
        return true;
    }

    public function execute()
    {
        $this->insert_id = 0;
        $this->affected_rows = 0;
        $this->resultRows = [];

        if (strpos($this->sql, 'SELECT id_artist, name FROM cybeat_artists WHERE LOWER(TRIM(name))') === 0) {
            $needle = mb_strtolower(trim((string) $this->params[0]));
            foreach ($this->db->artists as $artist) {
                if (mb_strtolower(trim($artist['name'])) === $needle) {
                    $this->resultRows[] = $artist;
                    break;
                }
            }
            return true;
        }

        if (strpos($this->sql, 'INSERT INTO cybeat_artists (name) VALUES') === 0) {
            $id = $this->db->nextArtistId++;
            $this->db->artists[$id] = [
                'id_artist' => $id,
                'name' => (string) $this->params[0],
            ];
            $this->insert_id = $id;
            $this->affected_rows = 1;
            return true;
        }

        if (strpos($this->sql, 'SELECT id_music FROM musics WHERE id_music IN') === 0) {
            foreach ($this->params as $musicId) {
                $musicId = (int) $musicId;
                if (isset($this->db->musics[$musicId])) {
                    $this->resultRows[] = ['id_music' => $musicId];
                }
            }
            return true;
        }

        if (strpos($this->sql, 'SELECT id_artist, name FROM cybeat_artists WHERE id_artist IN') === 0) {
            $matches = [];
            foreach ($this->params as $artistId) {
                $artistId = (int) $artistId;
                if (isset($this->db->artists[$artistId])) {
                    $matches[$artistId] = $this->db->artists[$artistId];
                }
            }
            ksort($matches);
            $this->resultRows = array_values($matches);
            return true;
        }

        if (strpos($this->sql, 'INSERT IGNORE INTO cybeat_music_artists') === 0) {
            $musicId = (int) $this->params[0];
            $artistId = (int) $this->params[1];
            $key = $musicId . ':' . $artistId;
            if (!isset($this->db->links[$key])) {
                $this->db->links[$key] = ['id_music' => $musicId, 'id_artist' => $artistId];
                $this->affected_rows = 1;
            }
            return true;
        }

        throw new RuntimeException('Unhandled SQL in FakeStatement: ' . $this->sql);
    }

    public function get_result()
    {
        return new FakeResult($this->resultRows);
    }

    public function close()
    {
    }
}

class FakeDb
{
    public $engines = [
        'cybeat_artists' => 'InnoDB',
        'cybeat_music_artists' => 'InnoDB',
        'musics' => 'InnoDB',
    ];
    public $artists = [];
    public $musics = [];
    public $links = [];
    public $nextArtistId = 1;
    public $committed = false;
    public $rolledBack = false;

    public function query($sql)
    {
        if (strpos($sql, 'information_schema.TABLES') !== false) {
            if (strpos($sql, "TABLE_NAME = 'cybeat_artists'") !== false) {
                return new FakeResult([
                    ['ENGINE' => $this->engines['cybeat_artists'] ?? null],
                ]);
            }
            $rows = [];
            foreach (['cybeat_artists', 'cybeat_music_artists', 'musics'] as $table) {
                $rows[] = ['TABLE_NAME' => $table, 'ENGINE' => $this->engines[$table] ?? null];
            }
            return new FakeResult($rows);
        }

        throw new RuntimeException('Unhandled query in FakeDb: ' . $sql);
    }

    public function prepare($sql)
    {
        return new FakeStatement($this, $sql);
    }

    public function begin_transaction()
    {
        $this->committed = false;
        $this->rolledBack = false;
        return true;
    }

    public function commit()
    {
        $this->committed = true;
        return true;
    }

    public function rollback()
    {
        $this->rolledBack = true;
        return true;
    }
}

function assertSame($expected, $actual, $message = '')
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            ($message ? $message . ': ' : '') .
            'Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)
        );
    }
}

function assertThrows($exceptionClass, $expectedStatus, $expectedCode, callable $fn)
{
    try {
        $fn();
    } catch (Throwable $error) {
        if (!($error instanceof $exceptionClass)) {
            throw new RuntimeException('Expected ' . $exceptionClass . ', got ' . get_class($error) . ': ' . $error->getMessage());
        }
        assertSame($expectedStatus, $error->httpStatus, 'HTTP status mismatch');
        assertSame($expectedCode, $error->errorCode, 'Error code mismatch');
        return;
    }

    throw new RuntimeException('Expected exception ' . $exceptionClass . ' was not thrown.');
}

return [
    'createArtist: trims name and creates record' => function () {
        $db = new FakeDb();
        $result = createArtist($db, '  Yorushika  ');

        assertSame(true, $db->committed, 'Transaction should commit');
        assertSame(1, $result['artist']['id_artist']);
        assertSame('Yorushika', $result['artist']['name']);
        assertSame('Yorushika', $db->artists[1]['name']);
    },

    'createArtist: rejects empty, comma, or >255 char names' => function () {
        $db = new FakeDb();
        assertThrows(ArtistCreateException::class, 422, 'invalid_name', function () use ($db) {
            createArtist($db, '   ');
        });
        assertThrows(ArtistCreateException::class, 422, 'invalid_name', function () use ($db) {
            createArtist($db, 'A, B');
        });
        assertThrows(ArtistCreateException::class, 422, 'invalid_name', function () use ($db) {
            createArtist($db, str_repeat('a', 256));
        });
    },

    'createArtist: rejects case-insensitive duplicate and rolls back' => function () {
        $db = new FakeDb();
        $db->artists = [1 => ['id_artist' => 1, 'name' => 'Ado']];
        $db->nextArtistId = 2;

        assertThrows(ArtistCreateException::class, 409, 'artist_exists', function () use ($db) {
            createArtist($db, '  ado ');
        });
        assertSame(true, $db->rolledBack, 'Transaction should roll back');
        assertSame(1, count($db->artists), 'Duplicate should not be inserted');
    },

    'createArtist: rejects non-InnoDB table' => function () {
        $db = new FakeDb();
        $db->engines['cybeat_artists'] = 'MyISAM';

        assertThrows(ArtistCreateException::class, 409, 'artist_create_requires_innodb', function () use ($db) {
            createArtist($db, 'New Artist');
        });
    },

    'mapArtistsToSongs: deduplicates IDs and counts new vs existing links' => function () {
        $db = new FakeDb();
        $db->musics = [10 => true, 20 => true];
        $db->artists = [
            1 => ['id_artist' => 1, 'name' => 'Artist One'],
            2 => ['id_artist' => 2, 'name' => 'Artist Two'],
        ];
        // Pre-existing link for (10, 1)
        $db->links = ['10:1' => ['id_music' => 10, 'id_artist' => 1]];

        $result = mapArtistsToSongs($db, [10, 20, 10], [2, 1, 2]);

        assertSame(true, $db->committed, 'Transaction should commit');
        assertSame(2, $result['music_count']);
        assertSame(2, $result['artist_count']);
        assertSame(4, $result['total_pairs']);
        assertSame(3, $result['linked_count']);
        assertSame(1, $result['already_linked_count']);
        assertSame([10, 20], $result['music_ids']);
        assertSame(1, $result['artists'][0]['id_artist']);
        assertSame(2, $result['artists'][1]['id_artist']);
        assertSame(4, count($db->links));
    },

    'mapArtistsToSongs: rejects invalid or empty ID lists' => function () {
        $db = new FakeDb();
        assertThrows(ArtistMapException::class, 422, 'invalid_music_ids', function () use ($db) {
            mapArtistsToSongs($db, [], [1]);
        });
        assertThrows(ArtistMapException::class, 422, 'invalid_music_ids', function () use ($db) {
            mapArtistsToSongs($db, [0], [1]);
        });
        assertThrows(ArtistMapException::class, 422, 'invalid_artist_ids', function () use ($db) {
            mapArtistsToSongs($db, [1], [true]);
        });
    },

    'mapArtistsToSongs: rejects missing music or artist IDs and rolls back' => function () {
        $db = new FakeDb();
        $db->musics = [10 => true];
        $db->artists = [1 => ['id_artist' => 1, 'name' => 'Artist One']];

        assertThrows(ArtistMapException::class, 404, 'music_not_found', function () use ($db) {
            mapArtistsToSongs($db, [10, 999], [1]);
        });
        assertSame(true, $db->rolledBack);

        assertThrows(ArtistMapException::class, 404, 'artist_not_found', function () use ($db) {
            mapArtistsToSongs($db, [10], [1, 888]);
        });
        assertSame(true, $db->rolledBack);
        assertSame(0, count($db->links));
    },

    'mapArtistsToSongs: rejects non-InnoDB table' => function () {
        $db = new FakeDb();
        $db->engines['cybeat_music_artists'] = 'MyISAM';

        assertThrows(ArtistMapException::class, 409, 'artist_map_requires_innodb', function () use ($db) {
            mapArtistsToSongs($db, [1], [1]);
        });
    },
];
