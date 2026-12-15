<?php

namespace LarabugLens;

use Throwable;

class Lens
{
    private const MAX_DEPTH = 6;
    private const MAX_ITEMS = 200;
    private const MAX_STRING = 5000;

    public static function send(mixed $value, ?string $file = null, ?int $line = null, string $type = 'dump'): void
    {
        $payload = [
            'id' => bin2hex(random_bytes(8)),
            'type' => $type,
            'time' => microtime(true),
            'project' => self::projectPath(),
            'file' => $file,
            'line' => $line,
            'value' => self::normalize($value),
        ];

        self::emit($payload);
    }

    /**
     * Envia um evento estruturado (query, log, request, job, exception).
     */
    public static function event(string $type, array $meta, mixed $value = null, ?string $file = null, ?int $line = null): void
    {
        self::emit([
            'id' => bin2hex(random_bytes(8)),
            'type' => $type,
            'time' => microtime(true),
            'project' => self::projectPath(),
            'file' => $file,
            'line' => $line,
            'meta' => self::normalize($meta)['items'] ?? [],
            'value' => $value === null ? null : self::normalize($value),
        ]);
    }

    private static function emit(array $payload): void
    {
        $json = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        if ($json !== false) {
            self::post($json);
        }
    }

    private static function endpoint(): string
    {
        $host = getenv('LENS_HOST') ?: '127.0.0.1';
        $port = getenv('LENS_PORT') ?: '9292';

        return "http://{$host}:{$port}/dump";
    }

    private static function post(string $json): void
    {
        if (! function_exists('curl_init')) {
            return;
        }

        try {
            $ch = curl_init(self::endpoint());
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $json,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => 150,
                CURLOPT_TIMEOUT_MS => 300,
                CURLOPT_NOSIGNAL => true,
            ]);
            curl_exec($ch);
        } catch (Throwable) {
            // Nunca derrubar a aplicação se o VS Code estiver fechado.
        }
    }

    private static function projectPath(): string
    {
        if (function_exists('base_path')) {
            try {
                return base_path();
            } catch (Throwable) {
            }
        }

        return getcwd() ?: '';
    }

    private static function normalize(mixed $value, int $depth = 0): mixed
    {
        if ($value === null || is_bool($value) || is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return is_finite($value) ? $value : (string) $value;
        }

        if (is_string($value)) {
            return mb_strlen($value) > self::MAX_STRING
                ? mb_substr($value, 0, self::MAX_STRING) . '… (' . mb_strlen($value) . ' chars)'
                : $value;
        }

        if (is_resource($value)) {
            return ['__type' => 'resource', '__class' => get_resource_type($value)];
        }

        if ($depth >= self::MAX_DEPTH) {
            return ['__type' => 'max-depth'];
        }

        if (is_array($value)) {
            $out = [];
            $i = 0;
            foreach ($value as $k => $v) {
                if ($i++ >= self::MAX_ITEMS) {
                    $out['…'] = (count($value) - self::MAX_ITEMS) . ' itens omitidos';
                    break;
                }
                $out[$k] = self::normalize($v, $depth + 1);
            }

            return ['__type' => 'array', '__count' => count($value), 'items' => $out];
        }

        if (is_object($value)) {
            return self::normalizeObject($value, $depth);
        }

        return (string) $value;
    }

    private static function normalizeObject(object $obj, int $depth): array
    {
        $class = get_class($obj);

        if ($obj instanceof Throwable) {
            return [
                '__type' => 'object',
                '__class' => $class,
                'items' => [
                    'message' => $obj->getMessage(),
                    'file' => $obj->getFile() . ':' . $obj->getLine(),
                    'trace' => array_slice(explode("\n", $obj->getTraceAsString()), 0, 15),
                ],
            ];
        }

        // Models/Collections do Laravel: usa toArray sem disparar novas queries.
        if (method_exists($obj, 'getAttributes') && method_exists($obj, 'getRelations')) {
            $data = $obj->getAttributes();
            foreach ($obj->getRelations() as $name => $rel) {
                $data[$name] = $rel;
            }

            return ['__type' => 'object', '__class' => $class, 'items' => self::normalize($data, $depth)['items'] ?? []];
        }

        if (method_exists($obj, 'all') && $obj instanceof \Traversable) {
            return ['__type' => 'object', '__class' => $class, 'items' => self::normalize($obj->all(), $depth)['items'] ?? []];
        }

        $props = [];
        foreach ((array) $obj as $k => $v) {
            $name = preg_replace('/^\0.*?\0/', '', (string) $k);
            $props[$name] = self::normalize($v, $depth + 1);
        }

        return ['__type' => 'object', '__class' => $class, 'items' => $props];
    }
}
