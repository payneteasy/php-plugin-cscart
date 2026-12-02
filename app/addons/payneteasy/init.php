<?php
// Preventing direct access to the script, because it must be included by the "include" directive.
defined('BOOTSTRAP') or die('Access denied');

fn_register_hooks(
    // The settings form does not show the saved control key: an empty field keeps it
    'update_payment_pre'
);
