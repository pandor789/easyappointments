<?php defined('BASEPATH') or exit('No direct script access allowed');

// Staging: fail closed until the operator explicitly configures a test SMTP sink.
$config['useragent'] = 'Easy!Appointments LAB';
$config['protocol'] = 'smtp';
$config['mailtype'] = 'html';
$config['smtp_host'] = 'mail.invalid';
$config['smtp_port'] = 2525;
$config['smtp_auth'] = false;
$config['smtp_crypto'] = '';
$config['smtp_debug'] = 0;
$config['from_address'] = 'lab@example.invalid';
$config['reply_to'] = 'lab@example.invalid';
$config['crlf'] = "\r\n";
$config['newline'] = "\r\n";
