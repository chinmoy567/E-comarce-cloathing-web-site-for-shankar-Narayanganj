<?php

/*
| Every spec folder shares Tests\TestCase. Files that touch the database add
| `uses(RefreshDatabase::class)` themselves; concurrency and migration tests
| must not, because MySQL DDL and second connections break the wrapping transaction.
*/

pest()->extend(Tests\TestCase::class)->in('shared', 'spec-*');
