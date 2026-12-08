<?php
/**
 * Psalm stubs for GLPI bootstrap constants that are not part of the plugin source.
 *
 * The production GLPI bootstrap defines GLPI_DOC_DIR before plugin services run.
 * Psalm does not load GLPI's complete runtime bootstrap during static analysis.
 */
define('GLPI_DOC_DIR', '/var/lib/glpi/files');
