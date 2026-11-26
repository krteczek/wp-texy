<?php
/**
 * Úklid při smazání pluginu přes administraci.
 * Obsah příspěvků a komentářů se nemaže (je uložen jako zdrojový Texy text).
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('texy_settings');
