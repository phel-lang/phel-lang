<?php

require __DIR__ . '/../vendor/autoload.php';

putenv('TODO_DB=' . __DIR__ . '/../var/todos.json');

\Phel::run(__DIR__ . '/..', 'todo-app.entry');
