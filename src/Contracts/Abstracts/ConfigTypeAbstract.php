<?php

declare(strict_types=1);

namespace ConfigToolkit\Contracts\Abstracts;

use ConfigToolkit\Contracts\Interfaces\ConfigTypeInterface;
use ERRORToolkit\Traits\ErrorLog;
use Exception;

/**
 * Abstrakte Basisklasse für alle ConfigType-Implementierungen.
 * Stellt gemeinsame Funktionalität wie Type-Casting bereit.
 */
abstract class ConfigTypeAbstract implements ConfigTypeInterface {
    use ErrorLog;

    /** Bekannte Typnamen; secret, default und any stammen aus Postman-Exporten und stehen für Text. */
    private const KNOWN_TYPES = [
        'float', 'double', 'int', 'integer', 'number', 'timestamp', 'date', 'datetime', 'bool', 'boolean',
        'array', 'json', 'list', 'null', 'text', 'string', 'secret', 'default', 'any',
    ];

    /**
     * Liefert den Wert eines key/value-Eintrags im angegebenen Typ. Ohne 'type' behält er
     * seinen JSON-Typ. Ein unbekannter Typname und ein Wert, der sich nicht umwandeln lässt,
     * werden gemeldet - ohne den Wert, darunter sind Zugangsdaten.
     *
     * @param array<string, mixed> $item Eintrag mit gesetztem 'key'
     * @throws Exception Wenn 'key' oder 'type' kein Text ist
     */
    protected function itemValue(int|string $section, array $item): mixed {
        $key = $item['key'] ?? null;
        if (!is_string($key) && !is_int($key)) {
            $this->logErrorAndThrow(Exception::class, "Ungültiger 'key' in '{$section}' - muss ein String sein.");
        }

        $value = $item['value'] ?? null;
        $type = $item['type'] ?? null;
        if ($type === null) {
            return $value ?? '';
        }
        if (!is_string($type)) {
            $this->logErrorAndThrow(Exception::class, "Ungültiger 'type' für '{$key}' in '{$section}' - muss ein String sein.");
        }

        $problem = $this->typeProblem($value, $type);
        if ($problem !== null) {
            $this->logWarning("Eintrag '{$key}' in '{$section}': {$problem}");
        }

        return $this->castValue($value, $type);
    }

    /**
     * Warum sich ein Wert nicht in den Typ umwandeln lässt; null, wenn alles passt. Null-Werte
     * haben je Typ eine Vorgabe (siehe castValue()).
     */
    protected function typeProblem(mixed $value, mixed $type): ?string {
        if ($type === null) {
            return null;
        }
        if (!is_string($type)) {
            return "'type' muss ein String sein.";
        }
        if (!in_array($type, self::KNOWN_TYPES, true)) {
            return "Unbekannter Typ '{$type}', der Wert gilt als Text.";
        }

        $convertible = $value === null || match ($type) {
            'float', 'double', 'int', 'integer', 'number' => is_numeric($value),
            'timestamp' => is_numeric($value) || (is_string($value) && strtotime($value) !== false),
            'date', 'datetime' => is_scalar($value) && strtotime((string) $value) !== false,
            'bool', 'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== null,
            'array', 'json', 'list' => is_array($value) || (is_string($value) && is_array(json_decode($value, true))),
            'null' => false,
            default => is_scalar($value),
        };

        return $convertible ? null : "Der Wert lässt sich nicht in den Typ '{$type}' umwandeln.";
    }

    /**
     * Dieselbe Prüfung für validate(): Typname und Umwandelbarkeit eines Eintrags.
     *
     * @param array<string, mixed> $item
     * @return list<string>
     */
    protected function itemTypeErrors(int|string $section, int|string $index, array $item): array {
        $problem = $this->typeProblem($item['value'] ?? null, $item['type'] ?? null);
        $key = $item['key'] ?? null;

        return $problem === null ? [] : ["Eintrag '" . (is_string($key) ? $key : $index) . "' in '{$section}': {$problem}"];
    }

    /**
     * Konvertiert einen Wert in den angegebenen Typ.
     *
     * Unterstützte Typen:
     * - float, double: Fließkommazahl
     * - int, integer, number: Ganzzahl
     * - timestamp: Unix-Zeitstempel
     * - date: Datum im Format Y-m-d
     * - datetime: Datum und Zeit im Format Y-m-d H:i:s
     * - bool, boolean: Wahrheitswert
     * - array: Array (JSON-String wird dekodiert)
     * - json: JSON-dekodiertes Array/Objekt
     * - null: Gibt null zurück
     * - text, string (default): Zeichenkette
     *
     * @param mixed $value Der zu konvertierende Wert.
     * @param string $type Der Zieltyp.
     * @return mixed Der konvertierte Wert.
     */
    protected function castValue(mixed $value, string $type): mixed {
        // Null-Werte früh behandeln
        if ($value === null) {
            return match ($type) {
                'float', 'double' => 0.0,
                'int', 'integer', 'number', 'timestamp' => 0,
                'bool', 'boolean' => false,
                'array', 'json', 'list' => [],
                'null' => null,
                default => '',
            };
        }

        return match ($type) {
            'float', 'double' => is_numeric($value) ? (float) $value : 0.0,
            'int', 'integer', 'number' => is_numeric($value) ? (int) $value : 0,
            'timestamp' => is_numeric($value) ? (int) $value : (strtotime($this->castToText($value)) ?: 0),
            'date' => $this->castToDate($value),
            'datetime' => $this->castToDateTime($value),
            'bool', 'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false,
            'array', 'json', 'list' => $this->castToArray($value),
            'null' => null,
            default => $this->castToText($value),
        };
    }

    /**
     * Ein Array hat keine Textform: Es wird leer statt zum Wort "Array".
     */
    private function castToText(mixed $value): string {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Konvertiert einen Wert in ein Datum (Y-m-d).
     */
    private function castToDate(mixed $value): ?string {
        $timestamp = strtotime($this->castToText($value));
        return $timestamp !== false ? date('Y-m-d', $timestamp) : null;
    }

    /**
     * Konvertiert einen Wert in Datum und Zeit (Y-m-d H:i:s).
     */
    private function castToDateTime(mixed $value): ?string {
        $timestamp = strtotime($this->castToText($value));
        return $timestamp !== false ? date('Y-m-d H:i:s', $timestamp) : null;
    }

    /**
     * Konvertiert einen Wert in ein Array.
     * JSON-Strings werden dekodiert, Arrays werden direkt zurückgegeben.
     *
     * @return array<mixed>
     */
    private function castToArray(mixed $value): array {
        if (is_array($value)) {
            return $value;
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    /**
     * Parst die Konfigurationsdaten in ein nutzbares Array.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    abstract public function parse(array $data): array;

    /**
     * Prüft, ob dieser ConfigType die gegebenen Daten verarbeiten kann.
     *
     * @param array<string, mixed> $data
     */
    abstract public static function matches(array $data): bool;

    /**
     * Validiert die Konfigurationsdaten und gibt gefundene Fehler zurück.
     *
     * @param array<string, mixed> $data
     * @return list<string>
     */
    abstract public function validate(array $data): array;
}
