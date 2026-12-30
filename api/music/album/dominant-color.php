<?php

global $ffprobePath, $db;
include '../../../database/mobile-music-player/api/connection.php';
require_once __DIR__ . '/../../image-dominant-color/get_color.php';

$json = file_get_contents('php://input');
$data = json_decode($json, true);

$albumId = isset($data['albumId']) ? (int) $data['albumId'] : 0;
$albumCover = isset($data['albumCover']) && is_string($data['albumCover']) ? trim($data['albumCover']) : '';

if ($albumCover != '') {
	$parsedCover = parse_url($albumCover);
	$scheme = strtolower((string) ($parsedCover['scheme'] ?? ''));
	$host = strtolower((string) ($parsedCover['host'] ?? ''));
	$allowedHosts = ['cdn.sibeux.my.id', 'cybeat.sibeux.my.id', 'sibeux.my.id'];

	if (!in_array($scheme, ['http', 'https'], true) || !in_array($host, $allowedHosts, true)) {
		sendJsonResponse([
			"status" => "error",
			"albumId" => $albumId,
			"reason" => "invalid image_url host",
		], 400);
		$db->close();
		exit;
	}

	$dominant_color = getDominantColors($albumCover, $db);

	if ($dominant_color != null) {
		sendJsonResponse([
			"status" => "success",
			"albumId" => $albumId,
			"dominant_color" => $dominant_color,
		]);
	} else {
		sendJsonResponse([
			"status" => "error",
			"albumId" => $albumId,
			"reason" => "dominant color null",
		], 400);
	}
} else {
	sendJsonResponse([
		"status" => "error",
		"albumId" => $albumId,
		"reason" => "image_url not set",
	], 400);
}
$db->close();