<?php defined('BASEPATH') or exit('No direct script access allowed');

/** Bookmarks from earlier LAB packages. */
final class Credits extends EA_Controller
{
    public function index(): void
    {
        method('get');
        redirect('about');
    }
}
