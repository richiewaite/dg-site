<?php
// Stops this folder from being listed if the web server ignores .htaccess.
http_response_code(403);
exit;
