<?php

namespace ControleOnline\Healthcheck\Tests;

use JsonSchema\Constraints\Constraint;
use JsonSchema\Constraints\Factory;
use JsonSchema\SchemaStorage;
use JsonSchema\Uri\Retrievers\PredefinedArray;
use JsonSchema\Uri\UriRetriever;
use JsonSchema\Validator;

trait SchemaAssertions
{
    private function assertMatchesSchema(string $schema, array $data): void
    {
        $this->assertJsonMatchesSchema($schema, (string) json_encode($data));
    }

    /** Validates the raw body: decoding to arrays would turn empty objects ({}) into lists. */
    private function assertJsonMatchesSchema(string $schema, string $json): void
    {
        $object = json_decode($json);
        $definition = json_decode((string) file_get_contents(dirname(__DIR__) . '/schema/' . $schema . '.schema.json'));
        $retriever = self::offlineSchemaRetriever();
        $validator = new Validator(new Factory(new SchemaStorage($retriever), $retriever));
        $validator->validate($object, $definition, Constraint::CHECK_MODE_VALIDATE_SCHEMA);

        self::assertTrue($validator->isValid(), json_encode($validator->getErrors(), JSON_PRETTY_PRINT));
    }

    /**
     * CHECK_MODE_VALIDATE_SCHEMA validates our schemas against their "$schema" meta-schema.
     * The draft 2020-12 meta-schemas are vendored under tests/fixtures/json-schema (copied
     * verbatim from json-schema.org) and served from memory, so the suite never needs the
     * network. Any other remote URI fails with ResourceNotFoundException (healthcheck-sdk#20).
     */
    private static function offlineSchemaRetriever(): UriRetriever
    {
        $base = 'https://json-schema.org/draft/2020-12/';
        $root = __DIR__ . '/fixtures/json-schema/draft/2020-12/';
        $schemas = [$base . 'schema' => (string) file_get_contents($root . 'schema.json')];
        foreach (glob($root . 'meta/*.json') ?: [] as $file) {
            $schemas[$base . 'meta/' . basename($file, '.json')] = (string) file_get_contents($file);
        }

        $retriever = new UriRetriever();
        $retriever->setUriRetriever(new PredefinedArray($schemas));

        return $retriever;
    }
}
