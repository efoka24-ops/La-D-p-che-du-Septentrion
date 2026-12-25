<?php

declare(strict_types=1);

namespace App\Newsroom\Blocks;

/** Carte par lien OpenStreetMap seulement (US2) : position, zoom et repère éventuel. */
final class MapUrl
{
    private function __construct(
        public readonly float $lat,
        public readonly float $lon,
        public readonly int $zoom,
        public readonly bool $marker,
    ) {
    }

    public static function parse(string $raw): ?self
    {
        $parts = Url::parts($raw);
        if ($parts === null || $parts[0] !== 'openstreetmap.org') {
            return null;
        }
        [, , $query, $fragment] = $parts;

        $lat = $lon = null;
        $zoom = 15;
        if (preg_match('#(?:^|&)map=(\d{1,2})/(-?\d{1,3}(?:\.\d+)?)/(-?\d{1,3}(?:\.\d+)?)#', $fragment, $m)) {
            [$zoom, $lat, $lon] = [(int) $m[1], (float) $m[2], (float) $m[3]];
        }
        $marker = isset($query['mlat'], $query['mlon']) && is_numeric($query['mlat']) && is_numeric($query['mlon']);
        if ($marker) {
            $lat = (float) $query['mlat'];
            $lon = (float) $query['mlon'];
        }
        if ($lat === null || $lon === null || $zoom < 1 || $zoom > 19 || abs($lat) > 90 || abs($lon) > 180) {
            return null;
        }

        return new self(round($lat, 5), round($lon, 5), $zoom, $marker);
    }

    /** @param array<string, mixed> $data */
    public static function fromData(array $data): self
    {
        return new self((float) $data['lat'], (float) $data['lon'], (int) $data['zoom'], (bool) $data['marker']);
    }

    public function url(): string
    {
        $map = sprintf('#map=%d/%s/%s', $this->zoom, $this->lat, $this->lon);

        return 'https://www.openstreetmap.org/' . ($this->marker ? sprintf('?mlat=%s&mlon=%s', $this->lat, $this->lon) : '') . $map;
    }

    public function embed(): string
    {
        // Emprise d'environ deux tuiles autour du point
        $dLon = 360 / (2 ** $this->zoom);
        $dLat = $dLon / 2;
        $bbox = sprintf('%.5f,%.5f,%.5f,%.5f', $this->lon - $dLon, $this->lat - $dLat, $this->lon + $dLon, $this->lat + $dLat);

        return 'https://www.openstreetmap.org/export/embed.html?bbox=' . $bbox . '&layer=mapnik'
            . ($this->marker ? sprintf('&marker=%s,%s', $this->lat, $this->lon) : '');
    }

    /** @return array<string, mixed> */
    public function toData(): array
    {
        return ['url' => $this->url(), 'lat' => $this->lat, 'lon' => $this->lon, 'zoom' => $this->zoom, 'marker' => $this->marker];
    }
}
