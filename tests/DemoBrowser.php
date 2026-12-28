<?php

namespace Tests;

use Laravel\Dusk\Browser;

class DemoBrowser extends Browser
{
    /**
     * Pause before replacing the visible state, without slowing condition polling.
     */
    public function demoPause(): static
    {
        if (config('dusk.demo')) {
            $this->pause((int) config('dusk.demo_delay_ms', 800));
        }

        return $this;
    }

    public function visit(mixed $url): static
    {
        $this->demoPause();

        return parent::visit($url);
    }

    public function refresh(): static
    {
        $this->demoPause();

        return parent::refresh();
    }

    public function back(): static
    {
        $this->demoPause();

        return parent::back();
    }

    public function forward(): static
    {
        $this->demoPause();

        return parent::forward();
    }

    public function type(mixed $field, mixed $value): static
    {
        $this->demoPause();

        return parent::type($field, $value);
    }

    public function append(mixed $field, mixed $value): static
    {
        $this->demoPause();

        return parent::append($field, $value);
    }

    public function clear(mixed $field): static
    {
        $this->demoPause();

        return parent::clear($field);
    }

    public function keys(mixed $selector, mixed ...$keys): static
    {
        $this->demoPause();

        return parent::keys($selector, ...$keys);
    }

    public function select(mixed $field, mixed $value = null): static
    {
        $this->demoPause();

        return func_num_args() === 1 ? parent::select($field) : parent::select($field, $value);
    }

    public function radio(mixed $field, mixed $value): static
    {
        $this->demoPause();

        return parent::radio($field, $value);
    }

    public function check(mixed $field, mixed $value = null): static
    {
        $this->demoPause();

        return parent::check($field, $value);
    }

    public function uncheck(mixed $field, mixed $value = null): static
    {
        $this->demoPause();

        return parent::uncheck($field, $value);
    }

    public function attach(mixed $field, mixed $path): static
    {
        $this->demoPause();

        return parent::attach($field, $path);
    }

    public function click(mixed $selector = null): static
    {
        $this->demoPause();

        return parent::click($selector);
    }

    public function clickLink(mixed $link, mixed $element = 'a'): static
    {
        $this->demoPause();

        return parent::clickLink($link, $element);
    }

    public function press(mixed $button): static
    {
        $this->demoPause();

        return parent::press($button);
    }

    public function pressAndWaitFor(mixed $button, mixed $seconds = 5): static
    {
        $this->demoPause();

        return parent::pressAndWaitFor($button, $seconds);
    }

    public function scrollIntoView(mixed $selector): static
    {
        $this->demoPause();

        return parent::scrollIntoView($selector);
    }

    public function value(mixed $selector, mixed $value = null): mixed
    {
        if ($value !== null) {
            $this->demoPause();
        }

        return parent::value($selector, $value);
    }
}
