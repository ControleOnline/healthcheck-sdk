<?php

namespace ControleOnline\Healthcheck;

final class Version
{
    /** Bumped on each release; sent in the registration payload. */
    public const SDK = '1.1.0';

    /** Version of the JSON contract (schema/*.schema.json). */
    public const CONTRACT = '1.1';
}
