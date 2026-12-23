<?php
require_once __DIR__ . '/../includes/bootstrap.php';
handleApi(function (): void {
    jsonResponse(['success' => true] + (new Task(db()))->statistics());
});
