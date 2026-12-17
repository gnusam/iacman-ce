<?php

return [
    'force_needs_provider' => '--force necesita la clave de un proveedor: no debe ocultar una caída en otro.',
    'stale' => ':key: ninguna recopilación correcta en las últimas :hours horas, omitido.',
    'gone' => ':key: :name (:type) no se devuelve desde el :date.',
    'breaker' => ':key: la última recopilación no devolvió :gone de los :active recursos activos, no se marcó ninguno. Si de verdad han desaparecido: php artisan iacman:reconcile-gone :key --force',
    'type_breaker' => ':key: la última recopilación no devolvió ningún recurso de tipo :type, los :gone activos no se marcaron. Si de verdad han desaparecido: php artisan iacman:reconcile-gone :key --force',
    'done' => ':count recurso(s) marcado(s) como dados de baja.',
    'would_mark' => ':count recurso(s) se marcarían como dados de baja, no se escribió nada.',
];
