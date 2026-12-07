<?php

class DailyCollection
{
    private $db;

    public function __construct(ReportDatabase $db)
    {
        $this->db = $db;
    }

    public function read($from, $to)
    {
        $robotics = "('robotic fee', 'robotics fee', 'robotic fees', 'robotics fees')";
        $days = [];
        $queries = [
            'monthly_fee' => "
                SELECT h.dat AS receipt_date, h.fee_dp AS amount, h.cncssn AS concession, h.chq_no,
                       COALESCE(SUM(l.fee), 0) AS line_total,
                       SUM(CASE WHEN t.ledger_component_type = 'Bus Fee'
                              OR t.type IN ('Bus Fee(Boys)', 'Bus Fee(Girls)') THEN l.fee ELSE 0 END) AS bus_fee,
                       SUM(CASE WHEN LOWER(TRIM(t.type)) IN $robotics THEN l.fee ELSE 0 END) AS robotic_fee
                FROM mnth_fee_1 h
                LEFT JOIN mnth_fee2 l ON l.mnth_fee1_sno = h.sno AND l.`left` = 0
                LEFT JOIN fee_type t ON t.sno = l.fee_type
                WHERE h.dat BETWEEN ? AND ?
                GROUP BY h.sno, h.dat, h.fee_dp, h.cncssn, h.chq_no",
            'annual_fee' => "
                SELECT h.dat AS receipt_date, h.fee_dp AS amount, h.cncssn AS concession, h.chq_no,
                       SUM(CASE WHEN LOWER(TRIM(t.type)) IN $robotics THEN l.fee ELSE 0 END) AS robotic_fee
                FROM annl_fee h
                LEFT JOIN annl_fee1 l ON l.annl_fee_id = h.id
                LEFT JOIN fee_type t ON t.sno = l.fee_type
                WHERE h.dat BETWEEN ? AND ?
                GROUP BY h.id, h.dat, h.fee_dp, h.cncssn, h.chq_no",
            'hostel_fee' => 'SELECT dat AS receipt_date, deposit AS amount, cncsn AS concession, chq_no
                FROM hstl_fee WHERE dat BETWEEN ? AND ?',
            'old_fee' => 'SELECT date AS receipt_date, fee_dp AS amount, cncssn AS concession, chq_no, fee_type
                FROM old_fee_submit WHERE date BETWEEN ? AND ? AND fee_type IN (1, 2)',
            'adhoc_fee' => "
                SELECT h.date AS receipt_date, h.amt AS amount, h.chq_no,
                       CASE WHEN LOWER(TRIM(t.type)) IN $robotics THEN h.amt ELSE 0 END AS robotic_fee
                FROM adhoc_fee h LEFT JOIN fee_type t ON t.sno = h.fee_type
                WHERE h.date BETWEEN ? AND ?",
            'non_scholar_fee' => "
                SELECT h.date AS receipt_date, h.amt AS amount, h.chq_no,
                       CASE WHEN LOWER(TRIM(t.type)) IN $robotics THEN h.amt ELSE 0 END AS robotic_fee
                FROM nonscholler_fee h LEFT JOIN fee_type t ON t.sno = h.fee_type
                WHERE h.date BETWEEN ? AND ?",
            'caution_fee' => 'SELECT date AS receipt_date, amt AS amount, chq_no
                FROM cautn_fee WHERE date BETWEEN ? AND ?',
        ];

        foreach ($queries as $category => $sql) {
            foreach ($this->db->rows($sql, [$from, $to]) as $receipt) {
                $date = $receipt['receipt_date'];
                if (!isset($days[$date])) {
                    $days[$date] = $this->day($date);
                }
                $this->addReceipt($days[$date], $category, $receipt);
            }
        }

        ksort($days);
        foreach ($days as &$day) {
            $day['bus_fee'] = round($day['bus_fee'], 2);
            $day['monthly_fee'] = round($day['monthly_fee'], 2);
        }
        unset($day);

        return array_values($days);
    }

    private function day($date)
    {
        return ['date' => $date] + array_fill_keys([
            'monthly_fee', 'bus_fee', 'old_monthly_fee', 'old_bus_fee', 'hostel_fee', 'old_hostel_fee',
            'adhoc_fee', 'robotic_fee', 'annual_fee', 'non_scholar_fee', 'caution_fee',
            'concession_amount', 'total_amount', 'receipt_count',
        ], 0) + [
            'latest_receipt_time' => null,
            'payment_modes' => array_fill_keys(['Cash', 'Online', 'RTGS', 'IMPS', 'Cheque', 'Paytm', 'Stripe'], 0),
        ];
    }

    private function addReceipt(array &$day, $category, array $receipt)
    {
        $amount = (float)$receipt['amount'];
        if ($category === 'old_fee') {
            $category = (int)$receipt['fee_type'] === 1 ? 'old_monthly_fee' : 'old_hostel_fee';
        }
        if ($category === 'monthly_fee' && $receipt['line_total'] > 0 && $receipt['bus_fee'] > 0) {
            // The header stores one net payment and concession for all monthly and bus lines.
            $busPayment = round($amount * $receipt['bus_fee'] / $receipt['line_total'], 2);
            $day['bus_fee'] += $busPayment;
            $day['monthly_fee'] += $amount - $busPayment;
        } else {
            $day[$category] += $amount;
        }
        $day['robotic_fee'] += isset($receipt['robotic_fee']) ? (float)$receipt['robotic_fee'] : 0;
        $day['concession_amount'] += isset($receipt['concession']) ? (float)$receipt['concession'] : 0;
        $day['total_amount'] += $amount;
        $day['receipt_count']++;
        $mode = ucfirst(strtolower(trim((string)$receipt['chq_no'])));
        if ($mode === 'Rtgs' || $mode === 'Imps') {
            $mode = strtoupper($mode);
        }
        if (!isset($day['payment_modes'][$mode])) {
            $mode = $mode === '' || preg_match('/\A0+\z/', $mode) ? 'Cash' : 'Cheque';
        }
        $day['payment_modes'][$mode] += $amount;
    }
}
