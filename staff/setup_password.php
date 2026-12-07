<?php
// Legacy first-time password entry point. The dashboard now handles
// forced resets inline, so forward there instead of 404ing.
require_once '../includes/auth.php';
requireLogin();
header("Location: dashboard.php?section=profile&force_reset=1");
exit;
