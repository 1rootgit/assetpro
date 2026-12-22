<?php
require __DIR__ . '/inc/bootstrap.php';
redirect(logged_in() ? 'dashboard.php' : 'login.php');
