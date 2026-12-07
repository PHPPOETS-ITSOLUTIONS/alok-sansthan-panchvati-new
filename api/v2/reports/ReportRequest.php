<?php

class ReportError extends RuntimeException
{
}

class ReportRequest
{
    private $query;

    public function __construct(array $query)
    {
        $this->query = $query;
    }

    public static function authorize(ReportConfig $config)
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
            header('Allow: GET');
            throw new ReportError('Method not allowed.', 405);
        }

        $secret = $config->get('ALOK_REPORTS_API_TOKEN');
        if ($secret === '') {
            throw new ReportError('Report API authentication is unavailable.', 503);
        }

        $header = isset($_SERVER['HTTP_AUTHORIZATION']) ? $_SERVER['HTTP_AUTHORIZATION'] : '';
        if ($header === '' && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $header = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }
        if (!preg_match('/\ABearer ([^\s,]+)\z/i', $header, $matches) || !hash_equals($secret, $matches[1])) {
            header('WWW-Authenticate: Bearer');
            throw new ReportError('A valid report API token is required.', 401);
        }
    }

    public function dateRange($defaultToToday)
    {
        $date = $this->value('date');
        $from = $this->value('date_from');
        $to = $this->value('date_to');
        $timezone = new DateTimeZone('Asia/Kolkata');
        if ($date !== null) {
            if ($from !== null || $to !== null) {
                throw new ReportError('Use either date or date_from and date_to.', 400);
            }
            $from = $to = $date;
        } elseif ($from === null && $to === null) {
            $today = $defaultToToday ? (new DateTimeImmutable('today', $timezone))->format('Y-m-d') : null;

            return [$today, $today];
        }

        foreach ([$from, $to] as $value) {
            $parsed = is_string($value) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value)
                ? DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone)
                : false;
            if (!$parsed || $parsed->format('Y-m-d') !== $value || $parsed->format('Y') === '0000') {
                throw new ReportError('Provide a valid date or both range boundaries in YYYY-MM-DD format.', 400);
            }
        }
        if ($from > $to) {
            throw new ReportError('date_from must be on or before date_to.', 400);
        }

        return [$from, $to];
    }

    public function positiveInteger($field)
    {
        $value = $this->value($field);
        if ($value === null) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new ReportError($field . ' must be a positive integer.', 400);
        }

        return $id;
    }

    public function dueFilters()
    {
        $filters = [];
        foreach (['student_class_id', 'section_id', 'medium_id', 'stream_id', 'month_id'] as $field) {
            $filters[$field] = $this->positiveInteger($field);
        }
        $filters['student_status'] = $this->choice('student_status', [
            'Continue', 'Discontinue', 'Temporary Discontinue', 'TC Issued', 'All',
        ]);
        foreach (['rte', 'hostel_facility'] as $field) {
            $filters[$field] = $this->choice($field, ['All', 'Yes', 'No']);
        }

        return $filters;
    }

    private function value($field)
    {
        return isset($this->query[$field]) ? $this->query[$field] : null;
    }

    private function choice($field, array $choices)
    {
        $value = $this->value($field);
        if ($value === null) {
            return $choices[0];
        }
        if (!in_array($value, $choices, true)) {
            throw new ReportError('Invalid ' . $field . '.', 400);
        }

        return $value;
    }
}
