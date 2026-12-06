<?php

namespace App\Support\Docs;

use Knuckles\Camel\Output\OutputEndpointData;
use Knuckles\Scribe\Writing\OpenApiSpecGenerators\OpenApiGenerator;

/**
 * Custom array query parameters generator for the way PHP parses them.
 */
class BracketArrayQueryParamsGenerator extends OpenApiGenerator
{
    private const ARRAY_SUFFIX = '[]';

    /**
     * @param  array<string, mixed>  $pathItem
     * @param  array<int, array{description: string, name: string, endpoints: OutputEndpointData[]}>  $groupedEndpoints
     * @return array<string, mixed>
     */
    public function pathItem(array $pathItem, array $groupedEndpoints, OutputEndpointData $endpoint): array
    {
        if (! isset($pathItem['parameters'])) {
            return $pathItem;
        }

        $pathItem['parameters'] = array_map($this->bracketArrayQueryParameter(...), $pathItem['parameters']);

        return $pathItem;
    }

    /**
     * @param  array<string, mixed>  $parameter
     * @return array<string, mixed>
     */
    private function bracketArrayQueryParameter(array $parameter): array
    {
        $isArrayQueryParameter = ($parameter['in'] ?? null) === 'query'
            && ($parameter['schema']['type'] ?? null) === 'array';

        if (! $isArrayQueryParameter || str_ends_with($parameter['name'], self::ARRAY_SUFFIX)) {
            return $parameter;
        }

        return [
            ...$parameter,
            'name' => $parameter['name'].self::ARRAY_SUFFIX,
            'style' => 'form',
            'explode' => true,
        ];
    }
}
