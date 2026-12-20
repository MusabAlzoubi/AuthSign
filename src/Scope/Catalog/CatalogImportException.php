<?php

declare(strict_types=1);

namespace AuthSign\Scope\Catalog;

/** The uploaded/fetched document cannot be used as a scope catalog. The message is safe to show. */
final class CatalogImportException extends \RuntimeException
{
}
