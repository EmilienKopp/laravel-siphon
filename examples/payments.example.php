<?php

/**
 * SpecForge definition file — Payments API
 *
 * Hand-written example. This is what a generated file looks like after
 * running: php artisan specforge:convert --api=payments --output=specforge/payments.php
 *
 * Edit freely. The smoke test command reads this file as-is.
 * Rules use standard Laravel validation syntax.
 */

return [

    '_meta' => [
        'source'        => 'https://api.payments.example.com/openapi.json',
        'generated_at'  => '2026-07-23T10:00:00+09:00',
        'http_base_url' => 'https://api.payments.example.com',
        'warnings'      => [
            'POST /orders/batch: oneOf on field `items` — only first branch validated, review manually',
        ],
    ],

    // ── GET /orders ──────────────────────────────────────────────────────────

    'GET /orders' => [
        'rules' => [
            'data'              => 'required|array',
            'data.*.id'         => 'required|uuid',
            'data.*.status'     => 'required|string|in:pending,processing,shipped,delivered,cancelled',
            'data.*.amount'     => 'required|numeric|min:0',
            'data.*.currency'   => 'required|string|size:3',
            'data.*.created_at' => 'required|date',
            'total'             => 'required|integer|min:0',
            'page'              => 'required|integer|min:1',
            'per_page'          => 'required|integer|min:1|max:100',
        ],
        'messages' => [
            'data.required'   => 'Response must contain a data array.',
            'total.required'  => 'Response must include total count for pagination.',
        ],
    ],

    // ── GET /orders/{id} ─────────────────────────────────────────────────────

    'GET /orders/{id}' => [
        'rules' => [
            'id'              => 'required|uuid',
            'status'          => 'required|string|in:pending,processing,shipped,delivered,cancelled',
            'customer_id'     => 'required|uuid',
            'amount'          => 'required|numeric|min:0',
            'currency'        => 'required|string|size:3',
            'items'           => 'required|array|min:1',
            'items.*.sku'     => 'required|string',
            'items.*.name'    => 'required|string',
            'items.*.qty'     => 'required|integer|min:1',
            'items.*.price'   => 'required|numeric|min:0',
            'created_at'      => 'required|date',
            'updated_at'      => 'required|date',
        ],
    ],

    // ── POST /orders ─────────────────────────────────────────────────────────

    'POST /orders' => [
        // 'request' rules are used by the #[ValidateSpec] inbound validator extension.
        // They are merged with (and win over) your FormRequest rules.
        'request' => [
            'customer_id'     => 'required|uuid',
            'items'           => 'required|array|min:1',
            'items.*.sku'     => 'required|string|max:64',
            'items.*.qty'     => 'required|integer|min:1',
            'currency'        => 'required|string|size:3',
        ],

        // 'rules' validate the response body — what comes back after the POST.
        'rules' => [
            'id'         => 'required|uuid',
            'status'     => 'required|string|in:pending',
            'amount'     => 'required|numeric|min:0',
            'created_at' => 'required|date',
        ],
    ],

    // ── POST /orders/batch ───────────────────────────────────────────────────

    'POST /orders/batch' => [
        'rules' => [
            'results'             => 'required|array',
            'results.*.id'        => 'required|uuid',
            'results.*.status'    => 'required|string',
            // TODO: oneOf on field `items` — only first branch validated, review manually
            'results.*.items'     => 'sometimes|array',
            'results.*.items.*.sku' => 'sometimes|string',
            'failed'              => 'required|integer|min:0',
            'succeeded'           => 'required|integer|min:0',
        ],
    ],

];
