<?php

use App\Models\Forms\Form;
use App\Service\Forms\FormSubmissionFormatter;

function formatterForField(string $type, mixed $value): FormSubmissionFormatter
{
    $fieldId = 'field-id';
    $form = new Form([
        'properties' => [[
            'id' => $fieldId,
            'name' => 'Field',
            'type' => $type,
        ]],
        'removed_properties' => [],
    ]);

    return (new FormSubmissionFormatter($form, [$fieldId => $value]))
        ->createLinks()
        ->showHiddenFields();
}

it('formats safe submission links consistently', function (string $type, mixed $value, string $expected) {
    $formatter = formatterForField($type, $value);

    expect($formatter->getCleanKeyValue())->toBe([
        'Field (field-id)' => $expected,
    ]);

    expect($formatter->getFieldsWithValue()[0])
        ->toMatchArray([
            'value' => $expected,
            'value_is_html' => true,
        ]);
})->with([
    'https url' => [
        'url',
        'https://example.com/path?a=1&b=2',
        '<a href="https://example.com/path?a=1&amp;b=2">https://example.com/path?a=1&amp;b=2</a>',
    ],
    'http url' => [
        'url',
        'http://example.com/path',
        '<a href="http://example.com/path">http://example.com/path</a>',
    ],
    'url without scheme' => [
        'url',
        'example.com/path',
        '<a href="https://example.com/path">example.com/path</a>',
    ],
    'email' => [
        'email',
        'person@example.com',
        '<a href="mailto:person@example.com">person@example.com</a>',
    ],
]);

it('renders unsafe or invalid links as escaped text', function (string $type, mixed $value, string $expected) {
    $formatter = formatterForField($type, $value);

    expect($formatter->getCleanKeyValue())->toBe([
        'Field (field-id)' => $expected,
    ]);

    expect($formatter->getFieldsWithValue()[0])
        ->toMatchArray([
            'value' => $expected,
            'value_is_html' => true,
        ]);
})->with([
    'javascript url' => [
        'url',
        'javascript://example.com/%0Aalert(1)',
        'javascript://example.com/%0Aalert(1)',
    ],
    'data url' => [
        'url',
        'data://text/html,<script>alert(1)</script>',
        'data://text/html,&lt;script&gt;alert(1)&lt;/script&gt;',
    ],
    'file url' => [
        'url',
        'file:///etc/passwd',
        'file:///etc/passwd',
    ],
    'ftp url' => [
        'url',
        'ftp://example.com/file',
        'ftp://example.com/file',
    ],
    'attribute injection' => [
        'url',
        'https://example.com/" onclick="alert(1)',
        'https://example.com/&quot; onclick=&quot;alert(1)',
    ],
    'url with explicit user info' => [
        'url',
        'https://trusted.example@evil.example/path',
        'https://trusted.example@evil.example/path',
    ],
    'url without scheme containing user info' => [
        'url',
        'trusted.example@evil.example/path',
        'trusted.example@evil.example/path',
    ],
    'invalid email' => [
        'email',
        'person@example.com" onclick="alert(1)',
        'person@example.com&quot; onclick=&quot;alert(1)',
    ],
    'non-scalar url' => [
        'url',
        ['https://example.com', '<script>alert(1)</script>'],
        'https://example.com, &lt;script&gt;alert(1)&lt;/script&gt;',
    ],
]);

function formatterForDate(array $field, mixed $value, ?string $language = null): FormSubmissionFormatter
{
    $form = new Form([
        'properties' => [['id' => 'date', 'name' => 'Date', 'type' => 'date', ...$field]],
        'removed_properties' => [],
        'language' => $language,
    ]);

    return (new FormSubmissionFormatter($form, ['date' => $value]))->showHiddenFields();
}

it('formats a date in the field\'s format, in the form\'s language', function (array $field, mixed $value, ?string $language, string $expected) {
    expect(formatterForDate($field, $value, $language)->getFieldsWithValue()[0]['value'])->toBe($expected);
})->with([
    'default' => [[], '2027-03-31', null, '31/03/2027'],
    'month first, with dashes' => [['date_format' => 'MM-dd-yyyy'], '2027-03-31', null, '03-31-2027'],
    'month and day names' => [['date_format' => 'EEEE, MMMM d, yyyy'], '2027-03-31', null, 'Wednesday, March 31, 2027'],
    'words in quotes' => [['date_format' => "d 'de' MMMM yyyy"], '2027-03-31', 'es', '31 de marzo 2027'],
    'in French' => [['date_format' => 'EEE d MMM yyyy'], '2027-03-31', 'fr', 'mer. 31 mars 2027'],
    'with a 12-hour time' => [['date_format' => 'MMM d, yyyy', 'with_time' => true, 'time_format' => '12'], '2027-03-31T18:05:00-07:00', null, 'Mar 31, 2027 6:05 PM'],
    'with a 24-hour time' => [['date_format' => 'MMM d, yyyy', 'with_time' => true, 'time_format' => '24'], '2027-03-31T08:05:00-07:00', null, 'Mar 31, 2027 08:05'],
    'with no time format' => [['date_format' => 'dd/MM/yyyy', 'with_time' => true], '2027-03-31T18:05:00-07:00', null, '31/03/2027 18:05'],
    'with a time pattern' => [['date_format' => 'dd.MM.yyyy', 'with_time' => true, 'time_format' => "H'h'mm"], '2027-03-31T08:05:00-07:00', 'fr', '31.03.2027 8h05'],
    'with hh:mm a' => [['date_format' => 'MM-dd-yyyy', 'with_time' => true, 'time_format' => 'hh:mm a'], '2027-03-31T09:30:00-07:00', null, '03-31-2027 09:30 AM'],
    'PM in Chinese, also late in the evening' => [['date_format' => 'MM-dd-yyyy', 'with_time' => true, 'time_format' => 'h:mm a'], '2026-12-07T21:30:00-08:00', 'zh', '12-07-2026 9:30 下午'],
    'a range' => [['date_format' => 'yyyy-MM-dd'], ['2027-03-31', '2027-04-02'], null, '2027-03-31 - 2027-04-02'],
]);

it('reads date-fns tokens and quoted words as Carbon\'s isoFormat does', function (string $pattern, string $expected) {
    expect(FormSubmissionFormatter::isoFormatFromDateFns($pattern))->toBe($expected);
})->with([
    ['dd/MM/yyyy', 'DD/MM/YYYY'],
    ['EEE, MMM d, yy', 'ddd, MMM D, YY'],
    ["d 'de' MMMM", 'D [de] MMMM'],
    ["'It''s' d", "[It's] D"],
    ["HH'h'mm", 'HH[h]mm'],
]);

it('reads the older time settings as time patterns', function (mixed $setting, string $expected) {
    expect(FormSubmissionFormatter::timePattern($setting))->toBe($expected);
})->with([
    ['24', 'HH:mm'],
    [24, 'HH:mm'],
    ['12', 'h:mm a'],
    [null, 'HH:mm'],
    ['h:mm a', 'h:mm a'],
]);
