<?php

declare(strict_types=1);

namespace Lou\Plugin\Newsletter;

use Lou\Http\Response;
use Lou\Plugin\AdminContext;

/** The Subscribers page: everyone who signed up through a form, and whether the newsletter service took them. */
final class AdminPages
{
    public function __construct(private readonly AdminContext $a)
    {
    }

    public function rGetSubscribers(): Response
    {
        $rows = $this->a->db->run('SELECT * FROM subscribers ORDER BY id DESC LIMIT 500')->fetchAll();
        return $this->a->page($this->a->tr('Subscribers'), 'subscribers', ['rows' => $rows]);
    }
}
