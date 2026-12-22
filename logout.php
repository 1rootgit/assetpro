<?php
require __DIR__ . '/inc/bootstrap.php';
if (is_post()) logout_session();
redirect('login.php');




