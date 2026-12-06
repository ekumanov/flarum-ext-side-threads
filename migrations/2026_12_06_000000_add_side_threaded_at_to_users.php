<?php

/*
 * This file is part of ekumanov/flarum-ext-side-threads.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Flarum\Database\Migration;

/*
 * A column, not a group: administrators hold every permission, and a group
 * would show up in the Edit User modal's wholesale group sync.
 */
return Migration::addColumns('users', [
    'side_threaded_at' => ['dateTime', 'nullable' => true],
]);
