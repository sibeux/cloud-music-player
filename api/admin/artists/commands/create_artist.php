<?php

class ArtistCreateException extends RuntimeException
{
    public $httpStatus;
    public $errorCode;

    public function __construct($httpStatus, $errorCode, $message)
    {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
        $this->errorCode = $errorCode;
    }
}

function normalizeCreateArtistName($rawName)
{
    $name = is_string($rawName) ? trim($rawName) : '';
    if ($name === '' || mb_strlen($name) > 255 || strpos($name, ',') !== false) {
        throw new ArtistCreateException(422, 'invalid_name', 'Enter a name up to 255 characters without commas.');
    }

    return $name;
}

function ensureArtistCreateTableTransactional($db)
{
    $result = $db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cybeat_artists'");
    $row = $result ? $result->fetch_assoc() : null;
    if ($result) {
        $result->free();
    }

    if (strtoupper((string) ($row['ENGINE'] ?? '')) !== 'INNODB') {
        throw new ArtistCreateException(409, 'artist_create_requires_innodb', 'The cybeat_artists table must use InnoDB for a safe insert.');
    }
}

function createArtist($db, $rawName)
{
    $name = normalizeCreateArtistName($rawName);
    ensureArtistCreateTableTransactional($db);
    $db->begin_transaction();

    try {
        $stmt = $db->prepare('SELECT id_artist, name FROM cybeat_artists WHERE LOWER(TRIM(name)) = LOWER(?) LIMIT 1 FOR UPDATE');
        $stmt->bind_param('s', $name);
        $stmt->execute();
        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($existing) {
            throw new ArtistCreateException(409, 'artist_exists', 'An artist with this name already exists.');
        }

        $stmt = $db->prepare('INSERT INTO cybeat_artists (name) VALUES (?)');
        $stmt->bind_param('s', $name);
        $stmt->execute();
        $artistId = (int) $stmt->insert_id;
        $stmt->close();

        $db->commit();

        return [
            'artist' => [
                'id_artist' => $artistId,
                'name' => $name,
            ],
        ];
    } catch (Throwable $error) {
        $db->rollback();
        throw $error;
    }
}
