<?php

namespace ControleOnline\Healthcheck\Tests;

use JsonSchema\Constraints\Constraint;
use JsonSchema\Validator;

trait SchemaAssertions
{
    private function assertMatchesSchema(string $schema, array $data): void
    {
        $object = json_decode((string) json_encode($data));
        $definition = json_decode((string) file_get_contents(dirname(__DIR__) . '/schema/' . $schema . '.schema.json'));
        $validator = new Validator();
        $validator->validate($object, $definition, Constraint::CHECK_MODE_VALIDATE_SCHEMA);

        self::assertTrue($validator->isValid(), json_encode($validator->getErrors(), JSON_PRETTY_PRINT));
    }
}
