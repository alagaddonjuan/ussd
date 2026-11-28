<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Api extends App_Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->authenticateRequest();
    }

    public function health()
    {
        $currencies = $this->db->select('id, name, symbol, isdefault')->get(db_prefix().'currencies')->result_array();
        $paymentModes = $this->db->select('id, name, active')->get(db_prefix().'payment_modes')->result_array();

        $this->jsonResponse([
            'ok' => true,
            'module' => 'q4i_api',
            'version' => '1.0.0',
            'currencies' => $currencies,
            'payment_modes' => $paymentModes,
        ]);
    }

    public function customers()
    {
        $method = strtoupper($this->input->method(true));
        if ($method === 'POST') {
            return $this->createCustomer();
        }

        $rows = $this->db
            ->select('userid, company, vat, phonenumber, country, city, default_currency, active')
            ->from(db_prefix().'clients')
            ->order_by('userid', 'DESC')
            ->limit(200)
            ->get()
            ->result_array();

        $this->jsonResponse($rows);
    }

    public function customers_search($query = '')
    {
        $term = trim(urldecode((string) $query));
        if ($term === '') {
            $this->jsonResponse([]);
            return;
        }

        $this->db->select('userid, company, vat, phonenumber, country, city, default_currency, active')
            ->from(db_prefix().'clients')
            ->group_start()
                ->like('company', $term)
                ->or_like('phonenumber', $term)
                ->or_like('vat', $term)
            ->group_end()
            ->limit(25);

        $this->jsonResponse($this->db->get()->result_array());
    }

    public function contacts_search($query = '')
    {
        $term = trim(urldecode((string) $query));
        if ($term === '') {
            $this->jsonResponse([]);
            return;
        }

        $this->db->select('id, userid, email, firstname, lastname, is_primary')
            ->from(db_prefix().'contacts')
            ->group_start()
                ->like('email', $term)
                ->or_like('firstname', $term)
                ->or_like('lastname', $term)
            ->group_end()
            ->limit(25);

        $this->jsonResponse($this->db->get()->result_array());
    }

    public function invoices()
    {
        $method = strtoupper($this->input->method(true));
        if ($method === 'POST') {
            return $this->createInvoice();
        }

        $clientId = (int) $this->input->get('clientid');

        $this->db->select('i.id, i.prefix, i.number, i.clientid, i.date, i.duedate, i.subtotal, i.total, i.currency, i.status, i.hash, c.company')
            ->from(db_prefix().'invoices i')
            ->join(db_prefix().'clients c', 'c.userid = i.clientid', 'left')
            ->order_by('i.id', 'DESC')
            ->limit(100);

        if ($clientId > 0) {
            $this->db->where('i.clientid', $clientId);
        }

        $rows = $this->db->get()->result_array();
        foreach ($rows as &$row) {
            if (function_exists('format_invoice_number')) {
                $row['formatted_number'] = format_invoice_number($row['id']);
            } else {
                $row['formatted_number'] = ($row['prefix'] ?? 'INV-').$row['number'];
            }
        }

        $this->jsonResponse($rows);
    }

    protected function createCustomer()
    {
        $input = $this->readInputPayload();
        $company = trim((string) ($input['company'] ?? ''));

        if ($company === '') {
            $this->jsonResponse(['status' => false, 'message' => 'Customer company name is required.'], 422);
            return;
        }

        $this->load->model('clients_model');

        $currencyId = (int) ($input['default_currency'] ?? 0);
        if ($currencyId <= 0) {
            $currencyId = $this->resolveDefaultCurrencyId();
        }

        $clientData = [
            'company' => $company,
            'phonenumber' => trim((string) ($input['phonenumber'] ?? '')),
            'country' => (int) ($input['country'] ?? 160),
            'default_currency' => $currencyId,
            'active' => isset($input['active']) ? (int) $input['active'] : 1,
        ];

        $userid = $this->clients_model->add($clientData);
        if (! $userid) {
            $this->jsonResponse(['status' => false, 'message' => 'Failed to create customer in Perfex CRM.'], 500);
            return;
        }

        $this->jsonResponse([
            'status' => true,
            'userid' => (int) $userid,
            'id' => (int) $userid,
            'message' => 'Customer created successfully.',
        ], 201);
    }

    protected function createInvoice()
    {
        $input = $this->readInputPayload();
        $clientId = (int) ($input['clientid'] ?? 0);

        if ($clientId <= 0) {
            $this->jsonResponse(['status' => false, 'message' => 'Valid clientid is required.'], 422);
            return;
        }

        $client = $this->db->where('userid', $clientId)->get(db_prefix().'clients')->row_array();
        if (! $client) {
            $this->jsonResponse(['status' => false, 'message' => "Perfex customer #{$clientId} not found."], 404);
            return;
        }

        $rawItems = $input['newitems'] ?? [];
        if (! is_array($rawItems) || empty($rawItems)) {
            $this->jsonResponse(['status' => false, 'message' => 'At least one invoice item (newitems) is required.'], 422);
            return;
        }

        $items = [];
        $computedTotal = 0.0;
        $idx = 1;
        foreach ($rawItems as $item) {
            if (! is_array($item)) {
                continue;
            }
            $qty = isset($item['qty']) ? (float) $item['qty'] : 1.0;
            $rate = isset($item['rate']) ? (float) $item['rate'] : 0.0;
            $computedTotal += ($qty * $rate);

            $items[$idx] = [
                'order' => $idx,
                'description' => (string) ($item['description'] ?? 'USSD & Communications Service'),
                'long_description' => (string) ($item['long_description'] ?? ''),
                'qty' => $qty,
                'rate' => $rate,
                'unit' => (string) ($item['unit'] ?? ''),
            ];
            $idx++;
        }

        if (empty($items)) {
            $this->jsonResponse(['status' => false, 'message' => 'No valid line items supplied.'], 422);
            return;
        }

        $this->load->model('invoices_model');

        $latestInvoice = $this->db->order_by('id', 'DESC')->limit(1)->get(db_prefix().'invoices')->row_array();

        $currencyId = (int) ($input['currency'] ?? 0);
        if (! $this->currencyExists($currencyId)) {
            $currencyId = ! empty($client['default_currency'])
                ? (int) $client['default_currency']
                : $this->resolveDefaultCurrencyId();
        }

        $requestedNumber = (int) ($input['number'] ?? 0);
        $number = ($requestedNumber > 0 && $requestedNumber < 100000000 && ! $this->invoiceNumberExists($requestedNumber))
            ? $requestedNumber
            : $this->resolveNextInvoiceNumber();

        $paymentModes = $input['allowed_payment_modes'] ?? [];
        if (! is_array($paymentModes) || empty($paymentModes)) {
            $paymentModes = $this->resolveActivePaymentModes($latestInvoice);
        } else {
            $paymentModes = array_values(array_filter(array_map('strval', $paymentModes), function ($v) {
                return $v !== '';
            }));
            if (empty($paymentModes)) {
                $paymentModes = $this->resolveActivePaymentModes($latestInvoice);
            }
        }

        $applyVat = ! isset($input['apply_vat']) || filter_var($input['apply_vat'], FILTER_VALIDATE_BOOLEAN);
        $taxInclusive = ! isset($input['tax_inclusive']) || filter_var($input['tax_inclusive'], FILTER_VALIDATE_BOOLEAN);
        $vatTax = $applyVat ? $this->resolveVatTax($latestInvoice) : null;

        $netSubtotal = 0.0;
        $grossTotal = 0.0;
        foreach ($items as $k => $item) {
            $qty = (float) $item['qty'];
            $inputRate = (float) $item['rate'];

            if ($vatTax && $vatTax['rate'] > 0) {
                if ($taxInclusive) {
                    $lineGross = round($qty * $inputRate, 2);
                    $netRate = round($inputRate / (1 + ($vatTax['rate'] / 100)), 2);
                    $items[$k]['rate'] = $netRate;
                    $netSubtotal += round($qty * $netRate, 2);
                    $grossTotal += $lineGross;
                } else {
                    $netSubtotal += round($qty * $inputRate, 2);
                    $grossTotal += round(($qty * $inputRate) * (1 + ($vatTax['rate'] / 100)), 2);
                }
                $items[$k]['taxname'] = [$vatTax['taxname']];
            } else {
                $lineTotal = round($qty * $inputRate, 2);
                $netSubtotal += $lineTotal;
                $grossTotal += $lineTotal;
            }
        }

        $subtotal = round($netSubtotal, 2);
        $totalTax = $vatTax ? round(max(0, $grossTotal - $subtotal), 2) : 0.0;
        $total = round($subtotal + $totalTax, 2);

        $saleAgent = (int) ($input['sale_agent'] ?? 0);
        if ($saleAgent <= 0) {
            $saleAgent = $this->resolveSaleAgent($latestInvoice);
        }

        $projectId = (int) ($input['project_id'] ?? 0);
        if ($projectId <= 0) {
            $projectId = $this->resolveClientProjectId($clientId);
        }

        $clientNote = trim((string) ($input['clientnote'] ?? ''));
        if ($clientNote === '') {
            $clientNote = (string) (get_option('predefined_clientnote_invoice')
                ?: ($latestInvoice['clientnote'] ?? 'Thank you for doing business with Q4 International. We appreciate your partnership and look forward to serving you.'));
        }

        $terms = trim((string) ($input['terms'] ?? ''));
        if ($terms === '') {
            $terms = (string) (get_option('predefined_terms_invoice')
                ?: ($latestInvoice['terms'] ?? 'Payment should be made within the stipulated payment period. Please ensure that all payments are made through approved company payment channels. For enquiries or payment clarification, kindly contact the Finance Department.'));
        }

        $billingStreet = (string) ($client['billing_street'] ?: $client['address'] ?: ($input['billing_street'] ?? 'Nigeria'));
        $billingCity = (string) ($client['billing_city'] ?: $client['city'] ?: '');
        $billingState = (string) ($client['billing_state'] ?: $client['state'] ?: '');
        $billingZip = (string) ($client['billing_zip'] ?: $client['zip'] ?: '');
        $billingCountry = (int) ($client['billing_country'] ?: $client['country'] ?: 160);

        $shippingStreet = (string) ($client['shipping_street'] ?: $billingStreet);
        $shippingCity = (string) ($client['shipping_city'] ?: $billingCity);
        $shippingState = (string) ($client['shipping_state'] ?: $billingState);
        $shippingZip = (string) ($client['shipping_zip'] ?: $billingZip);
        $shippingCountry = (int) ($client['shipping_country'] ?: $billingCountry);

        $invoiceData = [
            'clientid' => $clientId,
            'number' => $number,
            'date' => (string) ($input['date'] ?? date('Y-m-d')),
            'duedate' => (string) ($input['duedate'] ?? date('Y-m-d', strtotime('+7 days'))),
            'currency' => $currencyId,
            'sale_agent' => $saleAgent,
            'show_quantity_as' => (int) ($input['show_quantity_as'] ?? 1),
            'subtotal' => $subtotal,
            'total_tax' => $totalTax,
            'total' => $total,
            'adjustment' => 0,
            'discount_type' => '',
            'allowed_payment_modes' => $paymentModes,
            'billing_street' => $billingStreet,
            'billing_city' => $billingCity,
            'billing_state' => $billingState,
            'billing_zip' => $billingZip,
            'billing_country' => $billingCountry,
            'include_shipping' => 1,
            'show_shipping_on_invoice' => 1,
            'shipping_street' => $shippingStreet,
            'shipping_city' => $shippingCity,
            'shipping_state' => $shippingState,
            'shipping_zip' => $shippingZip,
            'shipping_country' => $shippingCountry,
            'clientnote' => $clientNote,
            'terms' => $terms,
            'newitems' => $items,
        ];

        if ($projectId > 0) {
            $invoiceData['project_id'] = $projectId;
        }

        $invoiceId = $this->invoices_model->add($invoiceData);
        if (! $invoiceId) {
            $this->jsonResponse(['status' => false, 'message' => 'Perfex invoices_model->add() failed to create invoice.'], 500);
            return;
        }

        $this->jsonResponse([
            'status' => true,
            'id' => (int) $invoiceId,
            'invoice_id' => (int) $invoiceId,
            'message' => 'Invoice created successfully.',
        ], 201);
    }

    protected function authenticateRequest()
    {
        if (get_option('q4i_api_enabled') !== '1') {
            $this->jsonResponse(['status' => false, 'message' => 'Q4I API Bridge is currently disabled in Perfex settings.'], 403);
            exit;
        }

        $expected = (string) get_option('q4i_api_token');
        $provided = (string) ($this->input->get_request_header('Authtoken', true)
            ?: $this->input->get_request_header('authtoken', true)
            ?: ($_SERVER['HTTP_AUTHTOKEN'] ?? '')
            ?: $this->input->get('authtoken'));

        if ($expected === '' || $provided === '' || ! hash_equals($expected, trim($provided))) {
            $this->jsonResponse(['status' => false, 'message' => 'Unauthorized: invalid or missing Authtoken.'], 401);
            exit;
        }
    }

    protected function readInputPayload()
    {
        $post = $this->input->post(null, true);
        if (is_array($post) && ! empty($post)) {
            return $post;
        }

        $raw = trim((string) file_get_contents('php://input'));
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    protected function resolveDefaultCurrencyId()
    {
        $base = $this->db->where('isdefault', 1)->get(db_prefix().'currencies')->row_array();
        if ($base) {
            return (int) $base['id'];
        }
        $first = $this->db->get(db_prefix().'currencies')->row_array();

        return $first ? (int) $first['id'] : 1;
    }

    protected function currencyExists($id)
    {
        if ($id <= 0) {
            return false;
        }

        return $this->db->where('id', $id)->count_all_results(db_prefix().'currencies') > 0;
    }

    protected function invoiceNumberExists($number)
    {
        return $this->db->where('number', (int) $number)->count_all_results(db_prefix().'invoices') > 0;
    }

    protected function resolveNextInvoiceNumber()
    {
        $opt = (int) get_option('next_invoice_number');
        if ($opt > 0 && $opt < 100000000) {
            while ($this->invoiceNumberExists($opt)) {
                $opt++;
            }

            return $opt;
        }

        $maxRow = $this->db
            ->select_max('number')
            ->where('number <', 100000000)
            ->get(db_prefix().'invoices')
            ->row_array();
        $maxExisting = (int) ($maxRow['number'] ?? 0);

        return max($maxExisting + 1, 1);
    }

    protected function resolveActivePaymentModes($latestInvoice = null)
    {
        if (is_array($latestInvoice) && ! empty($latestInvoice['allowed_payment_modes'])) {
            $raw = $latestInvoice['allowed_payment_modes'];
            $unserialized = is_string($raw) ? @unserialize($raw) : $raw;
            if (is_array($unserialized) && ! empty($unserialized)) {
                return array_values(array_map('strval', $unserialized));
            }
        }

        $this->db->where('active', 1);
        if ($this->db->field_exists('expenses_only', db_prefix().'payment_modes')) {
            $this->db->where('expenses_only', 0);
        }
        $modes = $this->db->get(db_prefix().'payment_modes')->result_array();
        if (! empty($modes)) {
            $defaults = array_values(array_filter($modes, function ($m) {
                return (int) ($m['selected_by_default'] ?? 0) === 1;
            }));
            $chosen = ! empty($defaults) ? $defaults : $modes;

            return array_map(function ($m) {
                return (string) $m['id'];
            }, $chosen);
        }

        return ['1'];
    }

    protected function resolveVatTax($latestInvoice = null)
    {
        if (is_array($latestInvoice) && ! empty($latestInvoice['id']) && $this->db->table_exists(db_prefix().'item_tax')) {
            $itemTax = $this->db
                ->where('rel_id', (int) $latestInvoice['id'])
                ->where('rel_type', 'invoice')
                ->limit(1)
                ->get(db_prefix().'item_tax')
                ->row_array();
            if ($itemTax && (float) ($itemTax['taxrate'] ?? 0) > 0) {
                $rate = (float) $itemTax['taxrate'];
                $name = trim((string) $itemTax['taxname']);

                return [
                    'name' => $name,
                    'rate' => $rate,
                    'taxname' => $name.'|'.$itemTax['taxrate'],
                ];
            }
        }

        if (! $this->db->table_exists(db_prefix().'taxes')) {
            return null;
        }

        $vat = $this->db
            ->where('LOWER(name) LIKE', '%vat%')
            ->limit(1)
            ->get(db_prefix().'taxes')
            ->row_array();
        if (! $vat) {
            $vat = $this->db
                ->where('taxrate >', 0)
                ->limit(1)
                ->get(db_prefix().'taxes')
                ->row_array();
        }
        if ($vat && (float) ($vat['taxrate'] ?? 0) > 0) {
            return [
                'name' => (string) $vat['name'],
                'rate' => (float) $vat['taxrate'],
                'taxname' => $vat['name'].'|'.$vat['taxrate'],
            ];
        }

        return null;
    }

    protected function resolveSaleAgent($latestInvoice = null)
    {
        if (is_array($latestInvoice) && ! empty($latestInvoice['sale_agent'])) {
            return (int) $latestInvoice['sale_agent'];
        }

        if (! $this->db->table_exists(db_prefix().'staff')) {
            return 0;
        }

        $staff = $this->db
            ->where('active', 1)
            ->order_by('admin', 'DESC')
            ->order_by('staffid', 'ASC')
            ->limit(1)
            ->get(db_prefix().'staff')
            ->row_array();

        return $staff ? (int) $staff['staffid'] : 0;
    }

    protected function resolveClientProjectId($clientId)
    {
        if (! $this->db->table_exists(db_prefix().'projects')) {
            return 0;
        }

        $ussdProj = $this->db
            ->where('clientid', (int) $clientId)
            ->where('LOWER(name) LIKE', '%ussd%')
            ->order_by('id', 'DESC')
            ->limit(1)
            ->get(db_prefix().'projects')
            ->row_array();
        if ($ussdProj) {
            return (int) $ussdProj['id'];
        }

        $latestProj = $this->db
            ->where('clientid', (int) $clientId)
            ->order_by('id', 'DESC')
            ->limit(1)
            ->get(db_prefix().'projects')
            ->row_array();

        return $latestProj ? (int) $latestProj['id'] : 0;
    }

    protected function jsonResponse($data, $statusCode = 200)
    {
        $this->output
            ->set_status_header($statusCode)
            ->set_content_type('application/json', 'utf-8')
            ->set_output(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
