<?php

use LarabugLens\Lens;

if (! function_exists('lens')) {
    /**
     * Envia uma ou mais variáveis para o Larabug Lens (VS Code).
     * Retorna o primeiro argumento, então pode ser usado inline.
     */
    function lens(mixed ...$vars): mixed
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0] ?? [];

        foreach ($vars as $var) {
            Lens::send($var, $trace['file'] ?? null, $trace['line'] ?? null);
        }

        return $vars[0] ?? null;
    }
}
