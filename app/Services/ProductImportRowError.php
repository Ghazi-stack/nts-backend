<?php

namespace App\Services;

/** A row a product import cannot write: it is counted as failed with this message. */
class ProductImportRowError extends \RuntimeException
{
}
