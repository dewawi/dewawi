<?php

// The volume measurement of product-volume-db.php with about 10,000 items, exchanged per category, under a memory limit of 512M.
// Run with: python3 tests/items/attribute-import-db.py product-volume-large-db.php
$volumeSize = 'large';
$volumeMemory = '512M';
require __DIR__.'/product-volume-db.php';
