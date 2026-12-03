<?php
/**
 * Load WordPress stand-ins, then the course block render callback.
 */

require_once __DIR__ . '/wordpress-stubs.php';
require_once dirname( __DIR__, 2 ) . '/src/course/block.php';
