<?php

class DueList
{
    private $db;

    public function __construct(ReportDatabase $db)
    {
        $this->db = $db;
    }

    public function read(array $filters, $from, $to)
    {
        $students = $this->students($filters);
        if (!$students) {
            return [];
        }

        $months = $this->months($filters['month_id'], $from, $to);
        $schedules = $this->schedules();
        $overrides = $this->monthlyOverrides();
        $monthlyPayments = $this->monthlyPayments($to);
        $hostelRates = $this->hostelRates();
        $hostelPayments = $this->hostelPayments($to);
        $oldBalances = $this->oldBalances();
        $oldPayments = $this->oldPayments($to);

        $rows = [];
        foreach ($students as $student) {
            $id = $student['id'];
            $scope = implode(':', [$student['cls'], $student['strm'], $student['md']]);
            $schedule = isset($schedules[$scope]) ? $schedules[$scope] : [];
            $adjusted = isset($overrides[$id]) ? $overrides[$id] : [];
            $paid = isset($monthlyPayments[$id]) ? $monthlyPayments[$id] : [];
            list($amounts, $dueMonths) = $this->monthlyDues($student, $schedule, $months, $adjusted, $paid);

            $scholar = $student['schlr_no'];
            $old = isset($oldBalances[$scholar]) ? $oldBalances[$scholar] : ['monthly_fee' => 0, 'hostel_fee' => 0];
            $paidOld = isset($oldPayments[$id]) ? $oldPayments[$id] : [];
            $amounts['old_monthly_fee'] = max(0, $old['monthly_fee'] - (isset($paidOld[1]) ? $paidOld[1] : 0));
            $amounts['old_hostel_fee'] = max(0, $old['hostel_fee'] - (isset($paidOld[2]) ? $paidOld[2] : 0));
            $amounts['hostel_fee'] = max(0, $this->hostelCharge($student, $hostelRates)
                - (isset($hostelPayments[$id]) ? $hostelPayments[$id] : 0));
            $total = array_sum($amounts);
            if ($total <= 0) {
                continue;
            }

            $rows[] = [
                'scholar_no' => (string)$scholar,
                'student_name' => trim(implode(' ', array_filter([
                    trim($student['fname']), trim($student['mname']), trim($student['lname']),
                ]))),
                'student_class_id' => $student['cls'] ? (int)$student['cls'] : null,
                'class_name' => $student['class_name'],
                'section_id' => $student['sec'] ? (int)$student['sec'] : null,
                'section_name' => $student['section_name'],
                'rte' => strcasecmp($student['rte'], 'Yes') === 0 ? 'YES' : 'NO',
                'mobile_no' => (string)$student['mno'],
                'status' => $student['student_status'],
                'due_months' => $dueMonths,
            ] + $amounts + ['total_amount' => $total];
        }

        return $rows;
    }

    private function students(array $filters)
    {
        if ($filters['student_status'] === 'Temporary Discontinue') {
            return [];
        }
        $status = "CASE WHEN tc.schlr_no_id IS NOT NULL THEN 'TC Issued'
                        WHEN s.continoue_discontinoue_status = 1 THEN 'Discontinue' ELSE 'Continue' END";
        $registration = $this->db->rows("SHOW COLUMNS FROM stdnt_reg LIKE 'hostel_reg'")
            ? 's.hostel_reg'
            : 'NULL';
        $sql = "SELECT s.id, s.schlr_no, s.fname, s.mname, s.lname, s.cls, s.sec, s.strm, s.md, s.mno,
                       s.rte, s.hstl, s.bs_fc, s.bus_station, s.gndr,
                       $registration AS hostel_reg, c.cls AS class_name, sc.section AS section_name,
                       $status AS student_status
                FROM stdnt_reg s
                LEFT JOIN class c ON c.sno = s.cls
                LEFT JOIN section sc ON sc.sno = s.sec
                LEFT JOIN (SELECT DISTINCT schlr_no_id FROM tc_serial_no WHERE status = 1) tc
                    ON tc.schlr_no_id = s.id";
        $conditions = [];
        $values = [];
        foreach (['student_class_id' => 'cls', 'section_id' => 'sec', 'medium_id' => 'md', 'stream_id' => 'strm'] as $key => $column) {
            if ($filters[$key] !== null) {
                $conditions[] = 's.' . $column . ' = ?';
                $values[] = $filters[$key];
            }
        }
        foreach (['rte' => 'rte', 'hostel_facility' => 'hstl'] as $key => $column) {
            if ($filters[$key] !== 'All') {
                $conditions[] = "(CASE WHEN LOWER(s.$column) = 'yes' THEN 'Yes' ELSE 'No' END) = ?";
                $values[] = $filters[$key];
            }
        }
        if ($filters['student_status'] !== 'All') {
            $conditions[] = "($status) = ?";
            $values[] = $filters['student_status'];
        }
        if ($conditions) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        return $this->db->rows($sql . ' ORDER BY s.cls, s.sec, s.fname, s.mname, s.lname, s.id', $values);
    }

    private function months($cutoff, $from, $to)
    {
        list($startYear, $endYear) = explode('-', $this->db->session());
        $months = [];
        $calendar = array_flip(['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec']);
        foreach ($this->db->rows('SELECT id, mnth_name, month_full_name, sno_deu_list FROM mnth_code ORDER BY sno_deu_list, id') as $month) {
            $code = strtolower(trim($month['mnth_name']));
            if (!isset($calendar[$code]) || ($cutoff !== null && $month['sno_deu_list'] > $cutoff)) {
                continue;
            }
            $number = $calendar[$code] + 1;
            $year = $number >= 4 ? $startYear : $endYear;
            $yearMonth = sprintf('%s-%02d', $year, $number);
            if ($from !== null && ($yearMonth < substr($from, 0, 7) || $yearMonth > substr($to, 0, 7))) {
                continue;
            }
            $month['mnth_name'] = $code;
            $months[] = $month;
        }

        return $months;
    }

    private function schedules()
    {
        $schedules = [];
        $sql = 'SELECT s.cls, s.strm, s.medium, f.m_f_c, f.amt, f.month_no, t.type,
                       t.ledger_component_type, t.station
                FROM cls_fee_comp_setup1 s
                JOIN (SELECT MIN(id) AS id FROM cls_fee_comp_setup1 GROUP BY cls, strm, medium) first_setup
                    ON first_setup.id = s.id
                JOIN cls_fee_comp_setup2 f ON f.setup1_id = s.id
                JOIN fee_type t ON t.sno = f.m_f_c
                ORDER BY f.id';
        foreach ($this->db->rows($sql) as $fee) {
            $scope = implode(':', [$fee['cls'], $fee['strm'], $fee['medium']]);
            $type = (int)$fee['m_f_c'];
            if (!isset($schedules[$scope][$type])) {
                $fee['month_no'] = array_map('intval', explode(',', $fee['month_no']));
                $schedules[$scope][$type] = $fee;
            }
        }

        return $schedules;
    }

    private function monthlyOverrides()
    {
        $overrides = [];
        foreach ($this->db->rows('SELECT schlr_no_id, fee_type, mnth, fee FROM edit_invoice ORDER BY id') as $row) {
            $overrides[$row['schlr_no_id']][$row['fee_type']][strtolower(trim($row['mnth']))] = (int)$row['fee'];
        }

        return $overrides;
    }

    private function monthlyPayments($to)
    {
        $sql = 'SELECT h.schlr_no_id, l.fee_type, LOWER(TRIM(l.mnth)) AS month_code, SUM(l.fee) AS paid
                FROM mnth_fee_1 h JOIN mnth_fee2 l ON l.mnth_fee1_sno = h.sno
                WHERE l.`left` = 0' . ($to === null ? '' : ' AND h.dat <= ?')
            . ' GROUP BY h.schlr_no_id, l.fee_type, LOWER(TRIM(l.mnth))';
        $payments = [];
        foreach ($this->db->rows($sql, $to === null ? [] : [$to]) as $row) {
            $payments[$row['schlr_no_id']][$row['fee_type']][$row['month_code']] = (int)$row['paid'];
        }

        return $payments;
    }

    private function monthlyDues(array $student, array $schedule, array $months, array $overrides, array $paid)
    {
        $amounts = array_fill_keys(['monthly_fee', 'bus_fee', 'robotic_fee', 'adhoc_fee', 'old_bus_fee'], 0);
        $dueMonths = [];
        foreach ($months as $month) {
            $due = false;
            $code = $month['mnth_name'];
            $monthId = (int)$month['id'];
            foreach ($schedule as $type => $fee) {
                if (!in_array($monthId, $fee['month_no'], true)) {
                    continue;
                }
                $category = $this->monthlyCategory($student, $fee);
                if ($category === null) {
                    continue;
                }
                $amount = isset($overrides[$type][$code]) ? $overrides[$type][$code] : (int)$fee['amt'];
                $settled = isset($paid[$type][$code]) ? $paid[$type][$code] : 0;
                $balance = max(0, $amount - $settled);
                $amounts[$category] += $balance;
                $due = $due || $balance > 0;
            }
            if ($due) {
                $dueMonths[] = $month['month_full_name'];
            }
        }

        return [$amounts, $dueMonths];
    }

    private function monthlyCategory(array $student, array $fee)
    {
        $name = strtolower(trim($fee['type']));
        if ($fee['ledger_component_type'] === 'Bus Fee' || in_array($name, ['bus fee(boys)', 'bus fee(girls)'], true)) {
            $gender = strtolower(trim($student['gndr']));
            if (strcasecmp($student['bs_fc'], 'Yes') !== 0
                || ($fee['station'] && $student['bus_station'] != $fee['station'])
                || ($name === 'bus fee(boys)' && $gender !== 'male')
                || ($name === 'bus fee(girls)' && $gender !== 'female')) {
                return null;
            }

            return 'bus_fee';
        }
        if (strcasecmp($student['rte'], 'Yes') === 0) {
            return null;
        }

        return in_array($name, ['robotic fee', 'robotics fee', 'robotic fees', 'robotics fees'], true)
            ? 'robotic_fee'
            : 'monthly_fee';
    }

    private function hostelRates()
    {
        $rates = [];
        foreach ($this->db->rows('SELECT * FROM hstl_fee_setup ORDER BY id DESC') as $row) {
            if (!isset($row['session']) || $row['session'] === $this->db->session()) {
                $rates[$row['class']][$row['status']][] = $row;
            }
        }

        return $rates;
    }

    private function hostelCharge(array $student, array $rates)
    {
        if (strcasecmp($student['hstl'], 'Yes') !== 0) {
            return 0;
        }
        $status = !$student['hostel_reg'] || $student['hostel_reg'] === $this->db->session() ? 1 : 2;
        if (!isset($rates[$student['cls']][$status])) {
            return 0;
        }
        foreach ($rates[$student['cls']][$status] as $rate) {
            if (empty($rate['gender_type']) || strcasecmp($rate['gender_type'], $student['gndr']) === 0) {
                return (int)$rate['total'];
            }
        }

        return 0;
    }

    private function hostelPayments($to)
    {
        $sql = 'SELECT schlr_no_id, SUM(amount) AS paid FROM hstl_fee'
            . ($to === null ? '' : ' WHERE dat <= ?') . ' GROUP BY schlr_no_id';
        $payments = [];
        foreach ($this->db->rows($sql, $to === null ? [] : [$to]) as $row) {
            $payments[$row['schlr_no_id']] = (int)$row['paid'];
        }

        return $payments;
    }

    private function oldBalances()
    {
        $balances = [];
        $sql = 'SELECT schlr_no, SUM(monthly_fee) AS monthly_fee, SUM(hostel_fee) AS hostel_fee
                FROM old_fee GROUP BY schlr_no';
        foreach ($this->db->rows($sql) as $row) {
            $balances[$row['schlr_no']] = $row;
        }

        return $balances;
    }

    private function oldPayments($to)
    {
        $sql = 'SELECT schlr_no_id, fee_type, SUM(amt) AS paid FROM old_fee_submit WHERE fee_type IN (1, 2)'
            . ($to === null ? '' : ' AND date <= ?') . ' GROUP BY schlr_no_id, fee_type';
        $payments = [];
        foreach ($this->db->rows($sql, $to === null ? [] : [$to]) as $row) {
            $payments[$row['schlr_no_id']][$row['fee_type']] = (int)$row['paid'];
        }

        return $payments;
    }
}
