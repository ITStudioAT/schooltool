<?php

use App\Services\TeachingSynchronisationGraph;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Encryption\Encrypter;

test('reports an unknown teaching table even when the assessment cache is installed', function (bool $target): void {
    $connection = new SQLiteConnection(new PDO('sqlite::memory:'), 'main');
    $connection->statement('CREATE TABLE teaching_assessment_cache (key TEXT PRIMARY KEY, value TEXT, expiration INTEGER)');
    $connection->statement('CREATE TABLE teaching_unknown_fixture (id INTEGER PRIMARY KEY)');

    expect(fn (): array => (new TeachingSynchronisationGraph)->capture($connection, 1, target: $target))
        ->toThrow(RuntimeException::class, 'Unbekannte Unterrichtstabelle teaching_unknown_fixture; Umfang zuerst prüfen.');
})->with(['source' => [false], 'target' => [true]]);

test('only independent and optional additional user columns are tolerated', function (): void {
    $source = teachingGraphFixture();
    $local = teachingGraphFixture();
    $graph = new TeachingSynchronisationGraph;
    $preference = ['name' => 'materials_calendar_show_timetable', 'type' => 'tinyint(1)', 'nullable' => false, 'default' => '0'];
    $local['columns']['users'] = [$preference];
    expect($graph->plan($source, $local, 1)['conflicts'])->toBe([]);

    $local['columns']['users'] = [[...$preference, 'default' => null]];
    expect($graph->plan($source, $local, 1)['conflicts'])->toContain('Schema unterscheidet sich: users.');

    $local['columns']['users'] = [[...$preference, 'name' => 'teaching_active_semester']];
    expect($graph->plan($source, $local, 1)['conflicts'])->toContain('Schema unterscheidet sich: users.');
});

test('excludes optional WebUntis observations from the shared date schema and import rows', function (): void {
    $source = teachingGraphFixture();
    $local = teachingGraphFixture();
    $graph = new TeachingSynchronisationGraph;
    $sharedColumn = ['name' => 'attendance', 'type' => 'json', 'nullable' => true];
    $localColumns = [
        ['name' => 'webuntis_topic_status', 'type' => 'varchar(8)', 'nullable' => true],
        ['name' => 'webuntis_topic_hashes', 'type' => 'json', 'nullable' => true],
        ['name' => 'webuntis_attendance_status', 'type' => 'varchar(8)', 'nullable' => true],
        ['name' => 'webuntis_checked_at', 'type' => 'timestamp', 'nullable' => true],
        ['name' => 'webuntis_schedule_key', 'type' => 'varchar(64)', 'nullable' => true],
    ];
    $source['columns']['teaching_course_dates'] = [$sharedColumn];
    $local['columns']['teaching_course_dates'] = [$sharedColumn, ...$localColumns];
    $source['tables']['teaching_courses'] = [['id' => 1, 'school_id' => 1, 'schoolyear_id' => 10, 'user_id' => 20]];
    $date = ['id' => 2, 'teaching_course_id' => 1, 'attendance' => '[]'];
    $source['tables']['teaching_course_dates'] = [$date];

    expect($graph->plan($source, $local, 1)['conflicts'])->toBe([]);
    $source['columns']['teaching_course_dates'] = [$sharedColumn, ...$localColumns];
    $source['tables']['teaching_course_dates'][0] += [
        'webuntis_topic_status' => 'entered',
        'webuntis_topic_hashes' => '[]',
        'webuntis_attendance_status' => 'entered',
        'webuntis_checked_at' => '2027-01-02 10:00:00',
        'webuntis_schedule_key' => str_repeat('a', 64),
    ];
    $plan = $graph->plan($source, $local, 1);
    expect($plan['conflicts'])->toBe([])
        ->and($plan['tables']['teaching_course_dates'])->toBe([$date]);

    $local['columns']['teaching_course_dates'] = [$sharedColumn];
    $plan = $graph->plan($source, $local, 1);
    expect($plan['conflicts'])->toBe([])
        ->and($plan['tables']['teaching_course_dates'])->toBe([$date]);

    $local['columns']['teaching_course_dates'] = [$sharedColumn, ...$localColumns];
    $local['columns']['teaching_course_dates'][0]['type'] = 'text';
    expect($graph->plan($source, $local, 1)['conflicts'])->toContain('Schema unterscheidet sich: teaching_course_dates.');

    $local['columns']['teaching_course_dates'][0] = $sharedColumn;
    $local['columns']['teaching_course_dates'][1]['nullable'] = false;
    expect($graph->plan($source, $local, 1)['conflicts'])->toContain('Schema unterscheidet sich: teaching_course_dates.');
});

test('teaching tools keep their relationships and histories when all local IDs differ', function (): void {
    $source = teachingGraphFixture();
    $local = teachingGraphFixture();
    $local['users'][0]['id'] = 40;
    $local['schoolyears'][0]['id'] = 11;
    $source['tables']['teaching_courses'] = [['id' => 1, 'school_id' => 1, 'schoolyear_id' => 10, 'user_id' => 20]];
    $source['tables']['mc_catalogs'] = [['id' => 2, 'school_id' => 1, 'owner_id' => 20, 'questions' => '[{"id":"q1"}]']];
    $source['tables']['mc_tests'] = [['id' => 3, 'school_id' => 1, 'schoolyear_id' => 10, 'owner_id' => 20, 'catalog_id' => 2,
        'pause_history' => '[{"teacher_id":20,"seconds":30}]']];
    $source['tables']['mc_attempts'] = [['id' => 4, 'test_id' => 3, 'student_id' => 20,
        'questions' => '[{"id":"q1"}]', 'answers' => '{"q1":["a1"]}', 'reopen_history' => '[{"teacher_id":20,"previous":{"score":2}}]']];
    $source['tables']['number_system_game_sessions'] = [['id' => 5, 'school_id' => 1, 'teacher_id' => 20, 'teaching_course_id' => 1]];
    $source['tables']['number_system_game_runs'] = [['id' => 6, 'session_id' => 5, 'user_id' => 20, 'history' => '[{"solved":true}]']];
    $source['tables']['number_system_game_members'] = [['id' => 7, 'session_id' => 5, 'run_id' => 6, 'user_id' => 20]];
    foreach (['teaching_courses' => 1, 'mc_catalogs' => 2, 'mc_tests' => 3, 'mc_attempts' => 4,
        'number_system_game_sessions' => 5, 'number_system_game_runs' => 6, 'number_system_game_members' => 7] as $table => $id) {
        $local['occupied_ids'][$table] = [$id];
        $local['max_ids'][$table] = 100;
    }

    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);

    expect($plan['conflicts'])->toBe([]);
    expect($plan['tables']['mc_catalogs'][0])->toMatchArray(['id' => 101, 'owner_id' => 40, 'questions' => '[{"id":"q1"}]']);
    expect($plan['tables']['mc_tests'][0])->toMatchArray(['id' => 101, 'catalog_id' => 101, 'owner_id' => 40, 'schoolyear_id' => 11]);
    expect(json_decode($plan['tables']['mc_tests'][0]['pause_history'], true))->toBe([['teacher_id' => 40, 'seconds' => 30]]);
    expect($plan['tables']['mc_attempts'][0])->toMatchArray(['id' => 101, 'test_id' => 101, 'student_id' => 40, 'answers' => '{"q1":["a1"]}']);
    expect(json_decode($plan['tables']['mc_attempts'][0]['reopen_history'], true)[0]['teacher_id'])->toBe(40);
    expect($plan['tables']['number_system_game_sessions'][0])->toMatchArray(['id' => 101, 'teacher_id' => 40, 'teaching_course_id' => 101]);
    expect($plan['tables']['number_system_game_runs'][0])->toMatchArray(['id' => 101, 'session_id' => 101, 'user_id' => 40, 'history' => '[{"solved":true}]']);
    expect($plan['tables']['number_system_game_members'][0])->toBe(['id' => 101, 'session_id' => 101, 'run_id' => 101, 'user_id' => 40]);
});

test('participant links transfer with their verified token without exporting encryption keys', function (): void {
    $encrypter = new Encrypter(str_repeat('a', 32), 'AES-256-CBC');
    $state = ['tables' => ['mc_attempts' => [['id' => 4, 'access_token' => $encrypter->encryptString('fixture-participant-token'),
        'access_token_hash' => hash('sha256', 'fixture-participant-token')]]]];

    expect((new TeachingSynchronisationGraph)->accessTokens($state, $encrypter))->toBe([4 => 'fixture-participant-token']);
});

test('unreadable or mismatched participant links fail closed', function (bool $wrongKey): void {
    $encrypter = new Encrypter(str_repeat('a', 32), 'AES-256-CBC');
    $state = ['tables' => ['mc_attempts' => [['id' => 4, 'access_token' => $encrypter->encryptString('fixture-participant-token'),
        'access_token_hash' => hash('sha256', $wrongKey ? 'fixture-participant-token' : 'different-token')]]]];
    $reader = $wrongKey ? new Encrypter(str_repeat('b', 32), 'AES-256-CBC') : $encrypter;

    expect(fn (): array => (new TeachingSynchronisationGraph)->accessTokens($state, $reader))
        ->toThrow(RuntimeException::class, 'Ein Multiple-Choice-Zugangslink konnte nicht sicher übertragen werden.');
})->with([false, true]);

function teachingGraphFixture(): array
{
    return ['tables' => array_fill_keys(array_keys(TeachingSynchronisationGraph::TABLES), []), 'columns' => [],
        'schoolyears' => [['id' => 10, 'school_id' => 1, 'from' => '2025-09-01', 'until' => '2026-08-31']],
        'users' => [['id' => 20, 'email' => 'teacher@example.test', 'import116_id' => null, 'teaching_behaviour_by_schoolyear' => '{"10":["good"]}']],
        'import116' => [], 'school_tools' => [], 'max_ids' => ['import116' => 100, 'users' => 100, 'schoolyears' => 100]];
}

test('remaps group weight members independently of relative grading part weights', function () {
    $source = teachingGraphFixture();
    $local = teachingGraphFixture();
    $source['tables']['teaching_entry_areas'] = [['id' => 30, 'school_id' => 1, 'schoolyear_id' => 10, 'user_id' => 20,
        'grading_part_groups' => json_encode([['id' => 'group', 'name' => 'Basisnote', 'weights' => [['teaching_entry_grading_part_id' => 40, 'weight' => 1.5]]]])]];
    $source['tables']['teaching_entry_grading_parts'] = [['id' => 40, 'school_id' => 1, 'schoolyear_id' => 10, 'user_id' => 20, 'teaching_entry_area_id' => 30, 'grading_group_id' => 'group', 'weight' => 3]];
    $local['max_ids']['teaching_entry_grading_parts'] = 100;
    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);
    expect($plan['conflicts'])->toBe([]);
    $groups = json_decode($plan['tables']['teaching_entry_areas'][0]['grading_part_groups'], true);
    expect($groups[0]['weights'][0])->toBe(['teaching_entry_grading_part_id' => $plan['maps']['teaching_entry_grading_parts'][40], 'weight' => 1.5]);
    expect($plan['tables']['teaching_entry_grading_parts'][0]['weight'])->toBe(3);
});

function teachingLinkedStudentFixture(): array
{
    $source = teachingGraphFixture();
    $local = teachingGraphFixture();
    $source['users'][0] = ['id' => 20, 'email' => 'cloud@example.test', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'import116_id' => 50];
    $local['users'][0] = ['id' => 40, 'email' => 'local@example.test', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'import116_id' => null];
    $student = ['id' => 50, 'school_id' => 1, 'schoolyear_id' => 10, 'student_code' => 'S1', 'user_id' => 20,
        'first_name' => 'Ada', 'last_name' => 'Lovelace', 'birth_date' => '2002-08-03', 'email' => 'cloud@example.test'];
    $source['import116'] = [$student];
    $local['import116'] = [[...$student, 'id' => 60, 'user_id' => 40, 'email' => 'local@example.test']];
    $local['user_roles'] = [40 => ['student']];

    return [$source, $local];
}

test('teaching synchronisation maps prefixed group references alongside their metadata', function () {
    [$source, $local] = teachingLinkedStudentFixture();
    $source['tables']['user_groups'] = [['id' => 80, 'school_id' => 1, 'created_by_user_id' => 20]];
    $source['tables']['user_group_members'] = [
        ['id' => 81, 'user_group_id' => 80, 'school_id' => 1, 'member_provider' => 'import116.student',
            'member_ref' => 'import116.student:50', 'meta' => '{"import116_id":50}', 'linked_user_id' => 20],
        ['id' => 82, 'user_group_id' => 80, 'school_id' => 1, 'member_provider' => 'user',
            'member_ref' => 'user:20', 'meta' => '{"user_id":20}', 'linked_user_id' => 20],
        ['id' => 83, 'user_group_id' => 80, 'school_id' => 1, 'member_provider' => 'import116.parent_contact',
            'member_ref' => 'import116.parent_contact:10:contact-key', 'meta' => '{"contact_key":"opaque"}'],
    ];

    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);

    expect($plan['conflicts'])->toBe([])
        ->and($plan['tables']['user_group_members'][0])->toMatchArray([
            'member_ref' => 'import116.student:60', 'meta' => '{"import116_id":60}', 'linked_user_id' => 40,
        ])
        ->and($plan['tables']['user_group_members'][1])->toMatchArray([
            'member_ref' => 'user:40', 'meta' => '{"user_id":40}', 'linked_user_id' => 40,
        ])
        ->and($plan['tables']['user_group_members'][2]['member_ref'])->toBe('import116.parent_contact:10:contact-key');
});

test('RFC-valid Unicode email addresses map existing accounts and teacher roster entries', function (string $email) {
    $source = teachingGraphFixture();
    $local = teachingGraphFixture();
    $source['users'][0]['email'] = $email;
    $local['users'][0]['email'] = $email;
    $local['users'][0]['id'] = 40;
    $teacher = ['id' => 21, 'school_id' => 1, 'email' => $email, 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'short' => 'AL'];
    $source['teachers'] = [$teacher];
    $local['teachers'] = [[...$teacher, 'id' => 137]];

    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);

    expect($plan['conflicts'])->toBe([])->and($plan['maps']['users'][20])->toBe(40)
        ->and($plan['new_users'])->toBe([])->and($plan['new_teachers'])->toBe([]);
})->with(['müller@example.test', 'teacher@büro.test']);

test('invalid email syntax still blocks account and roster creation', function () {
    $source = teachingGraphFixture();
    $source['users'][0]['email'] = 'invalid@@example.test';
    $source['teachers'] = [['id' => 21, 'email' => 'invalid@@example.test']];

    expect(implode(' ', (new TeachingSynchronisationGraph)->plan($source, teachingGraphFixture(), 1)['conflicts']))
        ->toContain('E-Mail-Zuordnung', 'Lehrerlisten-Identität');
});

test('changed student email reuses the proven existing account across years without changing login identity', function () {
    [$source, $local] = teachingLinkedStudentFixture();
    $source['schoolyears'][] = ['id' => 11, 'school_id' => 1, 'from' => '2026-09-01', 'until' => '2027-08-31'];
    $source['import116'][] = [...$source['import116'][0], 'id' => 51, 'schoolyear_id' => 11];
    $source['users'][0]['import116_id'] = 51;
    $source['tables']['teaching_courses'] = [['id' => 1, 'school_id' => 1, 'schoolyear_id' => 10]];
    $source['tables']['teaching_course_works'] = [['id' => 3, 'teaching_course_id' => 1,
        'groups' => '[{"student_ids":[20],"grades":[{"student_id":20,"grade":"1"}]}]']];

    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);

    expect($plan['conflicts'])->toBe([])->and($plan['maps']['users'][20])->toBe(40)
        ->and($plan['new_users'])->toBe([])->and($plan['updated_imports'][0]['user_id'])->toBe(40)
        ->and($plan['new_imports'][0]['user_id'])->toBe(40)
        ->and(array_keys($plan['users'][40]))->not->toContain('email')
        ->and(json_decode($plan['tables']['teaching_course_works'][0]['groups'], true)[0])
        ->toBe(['student_ids' => [40], 'grades' => [['student_id' => 40, 'grade' => '1']]])
        ->and($local['users'][0]['email'])->toBe('local@example.test');
});

test('surname corrections reuse the reciprocal student account without changing login identity', function () {
    [$source, $local] = teachingLinkedStudentFixture();
    $local['users'][0]['import116_id'] = 60;
    $local['users'][0]['last_name'] = 'Byron';
    $local['users'][0]['email'] = 'import116.60@schooltool.noemail';
    $local['import116'][0]['last_name'] = 'Byron';

    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);

    expect($plan['conflicts'])->toBe([])->and($plan['maps']['users'][20])->toBe(40)
        ->and($plan['new_users'])->toBe([])->and($plan['updated_imports'][0]['user_id'])->toBe(40)
        ->and($plan['updated_imports'][0]['last_name'])->toBe('Lovelace')
        ->and(array_keys($plan['users'][40]))->not->toContain('email', 'last_name');
});

test('surname corrections cannot bridge students without matching birthdates and first names', function (string $conflict) {
    [$source, $local] = teachingLinkedStudentFixture();
    $local['users'][0]['last_name'] = 'Byron';
    $local['import116'][0]['last_name'] = 'Byron';
    if ($conflict === 'missing birthdate') {
        $source['import116'][0]['birth_date'] = null;
        $local['import116'][0]['birth_date'] = null;
    } elseif ($conflict === 'different birthdate') {
        $local['import116'][0]['birth_date'] = '2001-08-03';
    } else {
        $local['import116'][0]['first_name'] = 'Other';
        $local['users'][0]['first_name'] = 'Other';
    }

    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);

    expect($plan['conflicts'])->not->toBe([])->and($plan['maps']['users'][20])->not->toBe(40);
})->with(['missing birthdate', 'different birthdate', 'different first name']);

test('student account links to a previous schoolyear are preserved when LIVE points to the same student in a new year', function () {
    [$source, $local] = teachingLinkedStudentFixture();
    $local['users'][0]['email'] = $source['users'][0]['email'];
    $local['users'][0]['import116_id'] = 60;
    $source['schoolyears'][] = ['id' => 11, 'school_id' => 1, 'from' => '2026-09-01', 'until' => '2027-08-31'];
    $source['import116'][] = [...$source['import116'][0], 'id' => 51, 'schoolyear_id' => 11];
    $source['users'][0]['import116_id'] = 51;

    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);

    expect($plan['conflicts'])->toBe([])->and($plan['users'][40]['import116_id'])->toBe(60)
        ->and($plan['new_imports'][0]['user_id'])->toBe(40)
        ->and($source['users'][0]['import116_id'])->toBe(51);
});

test('student accounts retain their new-year link when its reciprocal association is missing locally', function () {
    [$source, $local] = teachingLinkedStudentFixture();
    $year = ['id' => 11, 'school_id' => 1, 'from' => '2026-09-01', 'until' => '2027-08-31'];
    $source['schoolyears'][] = $year;
    $local['schoolyears'][] = $year;
    $source['import116'][] = [...$source['import116'][0], 'id' => 51, 'schoolyear_id' => 11];
    $source['users'][0]['import116_id'] = 51;
    $local['import116'][] = [...$local['import116'][0], 'id' => 61, 'schoolyear_id' => 11, 'user_id' => null];
    $local['users'][0]['import116_id'] = 61;

    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);

    expect($plan['conflicts'])->toBe([])->and($plan['maps']['users'][20])->toBe(40)
        ->and($plan['new_users'])->toBe([])->and($plan['users'][40]['import116_id'])->toBe(61)
        ->and($plan['updated_imports'][1]['user_id'])->toBe(40);
});

test('student bridge refuses a reverse link owned by another account even for the same student', function () {
    [$source, $local] = teachingLinkedStudentFixture();
    $local['users'][0]['import116_id'] = 61;
    $local['import116'][] = [...$local['import116'][0], 'id' => 61, 'user_id' => 41];

    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);

    expect($plan['conflicts'])->not->toBe([])->and($plan['maps']['users'][20])->not->toBe(40);
});

test('student bridge refuses conflicting names dates privileged accounts and reverse links', function (string $conflict) {
    [$source, $local] = teachingLinkedStudentFixture();
    if ($conflict === 'name') {
        $local['users'][0]['last_name'] = 'Other';
    } elseif ($conflict === 'birthdate') {
        $local['import116'][0]['birth_date'] = '2001-08-03';
    } elseif ($conflict === 'privilege') {
        $local['user_roles'][40][] = 'super_admin';
    } else {
        $local['users'][0]['import116_id'] = 61;
        $local['import116'][] = [...$local['import116'][0], 'id' => 61, 'student_code' => 'Other'];
    }

    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);

    expect($plan['maps']['users'][20])->not->toBe(40)->and($plan['conflicts'])->not->toBe([]);
})->with(['name', 'birthdate', 'privilege', 'reverse']);

test('student bridge never merges different accounts used in different years', function () {
    [$source, $local] = teachingLinkedStudentFixture();
    $year = ['id' => 11, 'school_id' => 1, 'from' => '2026-09-01', 'until' => '2027-08-31'];
    $source['schoolyears'][] = $year;
    $local['schoolyears'][] = $year;
    $source['import116'][] = [...$source['import116'][0], 'id' => 51, 'schoolyear_id' => 11];
    $local['users'][] = [...$local['users'][0], 'id' => 41, 'email' => 'other-local@example.test'];
    $local['import116'][] = [...$local['import116'][0], 'id' => 61, 'schoolyear_id' => 11, 'user_id' => 41];

    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);

    expect($plan['maps']['users'][20])->not->toBeIn([40, 41])->and($plan['conflicts'])->not->toBe([]);
});

test('deleted historical student aliases map only in proven import snapshots', function () {
    [$source, $local] = teachingLinkedStudentFixture();
    $source['missing_user_ids'] = [999];
    $snapshot = [...$source['import116'][0], 'user_id' => 999];
    $source['tables']['import116_run_changes'] = [['id' => 1, 'after_snapshot' => json_encode($snapshot)]];

    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);

    expect($plan['conflicts'])->toBe([])->and($plan['maps']['historical_users'][999])->toBe(40)
        ->and($plan['maps']['users'])->not->toHaveKey(999)
        ->and(json_decode($plan['tables']['import116_run_changes'][0]['after_snapshot'], true)['user_id'])->toBe(40)
        ->and($plan['new_users'])->toBe([]);

    $source['tables']['teaching_courses'] = [['id' => 1, 'school_id' => 1, 'schoolyear_id' => 10]];
    $source['tables']['teaching_course_works'] = [['id' => 3, 'teaching_course_id' => 1, 'groups' => '[{"student_ids":[999]}]']];
    expect(implode(' ', (new TeachingSynchronisationGraph)->plan($source, $local, 1)['conflicts']))->toContain('Eingebettete Schüleridentität fehlt');
});

test('historical aliases require global deletion proof and matching identity school year and email', function (string $conflict) {
    [$source, $local] = teachingLinkedStudentFixture();
    $source['missing_user_ids'] = $conflict === 'not-deleted' ? [] : [999];
    $snapshot = [...$source['import116'][0], 'user_id' => 999];
    if ($conflict !== 'not-deleted') {
        $field = ['school' => 'school_id', 'year' => 'schoolyear_id', 'name' => 'last_name', 'date' => 'birth_date', 'email' => 'email'][$conflict];
        $snapshot[$field] = in_array($field, ['school_id', 'schoolyear_id'], true) ? 999 : 'Different';
    }
    $source['tables']['import116_run_changes'] = [['id' => 1, 'after_snapshot' => json_encode($snapshot)]];

    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);

    expect($plan['maps']['historical_users'])->not->toHaveKey(999)->and($plan['conflicts'])->not->toBe([]);
})->with(['not-deleted', 'school', 'year', 'name', 'date', 'email']);

test('teaching planner remaps all years and embedded attendance and work identities', function () {
    $source = teachingGraphFixture();
    $local = teachingGraphFixture();
    $local['schoolyears'][0]['id'] = 30;
    $local['users'][0]['id'] = 40;
    $source['tables']['teaching_courses'] = [['id' => 1, 'school_id' => 1, 'schoolyear_id' => 10, 'user_id' => 20]];
    $source['tables']['teaching_course_dates'] = [['id' => 2, 'teaching_course_id' => 1,
        'attendance' => '{"s_20":true}', 'status' => '["att:20:1"]']];
    $source['tables']['teaching_course_works'] = [['id' => 3, 'teaching_course_id' => 1,
        'groups' => '[{"student_ids":[20],"grades":[{"student_id":20,"grade":"1"}]}]']];
    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);
    expect($plan['conflicts'])->toBe([])
        ->and($plan['tables']['teaching_courses'][0]['schoolyear_id'])->toBe(30)
        ->and($plan['tables']['teaching_courses'][0]['user_id'])->toBe(40)
        ->and($plan['tables']['teaching_course_dates'][0]['attendance'])->toBe('{"s_40":true}')
        ->and($plan['tables']['teaching_course_dates'][0]['status'])->toBe('["att:40:1"]')
        ->and(json_decode($plan['tables']['teaching_course_works'][0]['groups'], true)[0]['student_ids'])->toBe([40])
        ->and(json_decode($plan['users'][40]['teaching_behaviour_by_schoolyear'], true))->toBe([30 => ['good']]);
});

test('teaching planner creates missing identities and reports shared contact changes without deleting students', function () {
    $source = teachingGraphFixture();
    $local = teachingGraphFixture();
    $source['import116'] = [['id' => 50, 'school_id' => 1, 'schoolyear_id' => 10,
        'student_code' => 'S1', 'user_id' => null, 'mother_email' => 'new@example.test']];
    $local['import116'] = [['id' => 60, 'school_id' => 1, 'schoolyear_id' => 10,
        'student_code' => 'S1', 'user_id' => null, 'mother_email' => 'old@example.test']];
    $source['schoolyears'][] = ['id' => 11, 'school_id' => 1, 'from' => '2026-09-01', 'until' => '2027-08-31'];
    $source['users'][] = ['id' => 21, 'email' => 'new@example.test', 'import116_id' => null];
    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);
    expect($plan['conflicts'])->toBe([])->and($plan['new_years'])->toHaveCount(1)
        ->and($plan['new_users'])->toHaveCount(1)
        ->and($plan['updated_imports'][0]['id'])->toBe(60)
        ->and($plan['changed_contacts'][0]['fields'])->toContain('mother_email');
});

test('foreign school ID collisions remap direct children and embedded teaching references together', function () {
    $source = teachingGraphFixture();
    $local = teachingGraphFixture();
    $local['users'][0]['id'] = 40;
    $local['occupied_ids'] = ['teaching_courses' => [1], 'teaching_course_works' => [3]];
    $local['max_ids']['teaching_courses'] = 100;
    $local['max_ids']['teaching_course_works'] = 200;
    $source['tables']['teaching_courses'] = [['id' => 1, 'school_id' => 1, 'schoolyear_id' => 10, 'user_id' => 20]];
    $source['tables']['teaching_course_works'] = [['id' => 3, 'teaching_course_id' => 1,
        'groups' => '[{"teaching_course_id":1,"student_ids":[20]}]']];
    $source['tables']['teaching_course_student_entries'] = [['id' => 4, 'teaching_course_id' => 1,
        'teaching_course_work_id' => 3, 'user_id' => 20]];
    $source['tables']['import116_run_changes'] = [['id' => 5,
        'before_snapshot' => '{"teaching_course_id":1,"teaching_course_work_id":3,"user_id":20}']];

    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);

    expect($plan['conflicts'])->toBe([])
        ->and($plan['tables']['teaching_courses'][0]['id'])->toBe(101)
        ->and($plan['tables']['teaching_course_works'][0]['id'])->toBe(201)
        ->and($plan['tables']['teaching_course_works'][0]['teaching_course_id'])->toBe(101)
        ->and(json_decode($plan['tables']['teaching_course_works'][0]['groups'], true)[0])
        ->toBe(['teaching_course_id' => 101, 'student_ids' => [40]])
        ->and($plan['tables']['teaching_course_student_entries'][0]['teaching_course_work_id'])->toBe(201)
        ->and($plan['tables']['teaching_course_student_entries'][0]['teaching_course_id'])->toBe(101)
        ->and(json_decode($plan['tables']['import116_run_changes'][0]['before_snapshot'], true))
        ->toBe(['teaching_course_id' => 101, 'teaching_course_work_id' => 201, 'user_id' => 40])
        ->and($source['tables']['teaching_courses'][0]['id'])->toBe(1)
        ->and($local['occupied_ids']['teaching_courses'])->toBe([1]);
});

test('shared student timetable planning fields are preserved while contact fields update', function () {
    $source = teachingGraphFixture();
    $local = teachingGraphFixture();
    $student = ['id' => 50, 'school_id' => 1, 'schoolyear_id' => 10, 'student_code' => 'S1', 'user_id' => null,
        'mother_email' => 'cloud@example.test', 'study_selection' => '{"cloud":true}', 'course_results' => '{"grade":1}'];
    $source['import116'] = [$student];
    $student['mother_email'] = 'local@example.test';
    $student['study_selection'] = '{"local":true}';
    $student['course_results'] = '{"grade":2}';
    $local['import116'] = [$student];
    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);
    expect($plan['conflicts'])->toBe([])
        ->and($plan['updated_imports'][0]['mother_email'])->toBe('cloud@example.test')
        ->and($plan['updated_imports'][0]['study_selection'])->toBe('{"local":true}')
        ->and($plan['updated_imports'][0]['course_results'])->toBe('{"grade":2}');
});

test('reciprocal synthetic student accounts map without replacing their identity or privileges', function () {
    $source = teachingGraphFixture();
    $local = teachingGraphFixture();
    $source['users'][0] = ['id' => 20, 'email' => 'student@example.test', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'import116_id' => 50];
    $local['users'][0] = ['id' => 40, 'email' => 'import116.60@schooltool.noemail', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'import116_id' => 60];
    $source['import116'] = [['id' => 50, 'school_id' => 1, 'schoolyear_id' => 10, 'student_code' => 'S1', 'user_id' => 20, 'first_name' => 'Ada', 'last_name' => 'Lovelace']];
    $local['import116'] = [['id' => 60, 'school_id' => 1, 'schoolyear_id' => 10, 'student_code' => 'S1', 'user_id' => 40, 'first_name' => 'Ada', 'last_name' => 'Lovelace']];
    $local['user_roles'] = [40 => ['student']];
    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);
    expect($plan['conflicts'])->toBe([])->and($plan['new_users'])->toBe([])
        ->and($plan['maps']['users'][20])->toBe(40)->and($plan['maps']['import116'][50])->toBe(60);
    $local['user_roles'][40][] = 'super_admin';
    expect((new TeachingSynchronisationGraph)->plan($source, $local, 1)['conflicts'])->not->toBe([]);
});

test('missing LIVE links preserve local shared accounts and their association with another schoolyear', function () {
    $source = teachingGraphFixture();
    $local = teachingGraphFixture();
    $local['users'][0]['id'] = 40;
    $local['users'][0]['import116_id'] = 61;
    $local['schoolyears'][] = ['id' => 11, 'school_id' => 1, 'from' => '2026-09-01', 'until' => '2027-08-31'];
    $source['import116'] = [['id' => 50, 'school_id' => 1, 'schoolyear_id' => 10,
        'student_code' => 'S1', 'user_id' => null, 'mother_email' => 'cloud@example.test']];
    $local['import116'] = [
        ['id' => 60, 'school_id' => 1, 'schoolyear_id' => 10, 'student_code' => 'S1', 'user_id' => 40, 'mother_email' => 'local@example.test'],
        ['id' => 61, 'school_id' => 1, 'schoolyear_id' => 11, 'student_code' => 'S1', 'user_id' => 40],
    ];

    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);

    expect($plan['conflicts'])->toBe([])
        ->and($plan['updated_imports'][0]['user_id'])->toBe(40)
        ->and($plan['updated_imports'][0]['mother_email'])->toBe('cloud@example.test')
        ->and($plan['changed_contacts'][0]['fields'])->not->toContain('user_id')
        ->and($plan['users'][40]['import116_id'])->toBe(61)
        ->and($source['import116'][0]['user_id'])->toBeNull()
        ->and($source['users'][0]['import116_id'])->toBeNull();
});

test('explicit different LIVE links still block changes to existing shared relationships', function () {
    $source = teachingGraphFixture();
    $local = teachingGraphFixture();
    $source['users'][0]['import116_id'] = 50;
    $local['users'][0]['id'] = 40;
    $local['users'][0]['import116_id'] = 61;
    $source['import116'] = [['id' => 50, 'school_id' => 1, 'schoolyear_id' => 10, 'student_code' => 'S1', 'user_id' => 20]];
    $local['import116'] = [['id' => 60, 'school_id' => 1, 'schoolyear_id' => 10, 'student_code' => 'S1', 'user_id' => 41]];

    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);

    expect(implode(' ', $plan['conflicts']))->toContain('Schüler-Kontozuordnung #60', 'Schülerverknüpfung des Kontos #40');
});

test('unresolvable explicit LIVE account links cannot be silently discarded', function () {
    $source = teachingGraphFixture();
    $source['users'][0]['import116_id'] = 999;

    expect(implode(' ', (new TeachingSynchronisationGraph)->plan($source, teachingGraphFixture(), 1)['conflicts']))
        ->toContain('Schülerverknüpfung des Cloud-Kontos #20 fehlt');
});

test('JSON aliases require a proven MariaDB JSON validity constraint', function () {
    $source = teachingGraphFixture();
    $local = teachingGraphFixture();
    $source['columns']['teaching_courses'] = [['name' => 'teaching_student_grade_columns', 'type' => 'longtext']];
    $local['columns']['teaching_courses'] = [['name' => 'teaching_student_grade_columns', 'type' => 'json']];
    $local['json_columns']['teaching_courses'] = ['teaching_student_grade_columns'];
    expect((new TeachingSynchronisationGraph)->plan($source, $local, 1)['conflicts'])->not->toBe([]);
    $source['json_columns']['teaching_courses'] = ['teaching_student_grade_columns'];
    expect((new TeachingSynchronisationGraph)->plan($source, $local, 1)['conflicts'])->toBe([]);
});

test('teaching planner collects incomplete graphs and mismatched identities instead of dropping rows', function () {
    $source = teachingGraphFixture();
    $local = teachingGraphFixture();
    $local['users'][] = $local['users'][0];
    $source['tables']['teaching_course_student_entry_notifications'] = [['id' => 1, 'teaching_course_student_entry_id' => 999]];
    $plan = (new TeachingSynchronisationGraph)->plan($source, $local, 1);
    expect(implode(' ', $plan['conflicts']))->toContain('E-Mail-Zuordnung', 'Beziehung');
});
