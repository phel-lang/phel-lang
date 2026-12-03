<?php

require __DIR__ . '/../vendor/autoload.php';

putenv('TODO_DB=' . __DIR__ . '/../todos.json');

\Phel::run(__DIR__ . '/..', 'todo-api.entry');
