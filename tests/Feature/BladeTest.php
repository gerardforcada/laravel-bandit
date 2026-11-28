<?php

use Forcada\Bandit\Facades\Bandit;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Exceptions;

beforeEach(fn () => $this->weights(['a' => 0, 'b' => 1, 'c' => 0]));

it('renders the slot of the variant', function () {
    $this->visit('/component')->assertSee('BBB')->assertDontSee('AAA')->assertDontSee('CCC');
});

it('renders only the block of the variant with the directive', function () {
    $this->visit('/directive')->assertSee('BBB')->assertDontSee('AAA')->assertDontSee('CCC');

    expect($this->stats('b')['impressions'])->toBe(1);
});

it('renders the default slot when the variant has none', function () {
    $this->app['router']->middleware('web')->get('/partial', fn () => Blade::render(
        '<x-bandit name="hero"><x-slot:a>AAA</x-slot> DEFAULT</x-bandit>',
    ));

    $this->visit('/partial')->assertSee('DEFAULT')->assertDontSee('AAA');
});

it('finds slots of variants with dashes', function () {
    Bandit::define('plan', ['variants' => ['old-price', 'new-price'], 'goal' => 'signup']);
    $this->weights(['old-price' => 0, 'new-price' => 1], experiment: 'plan', control: 'old-price');

    $this->app['router']->middleware('web')->get('/plan', fn () => Blade::render(
        '<x-bandit name="plan"><x-slot:old-price>OLD</x-slot><x-slot name="new-price">NEW</x-slot></x-bandit>',
    ));
    $this->app['router']->middleware('web')->get('/plan-inline', fn () => Blade::render(
        '<x-bandit name="plan"><x-slot:old-price>OLD</x-slot><x-slot:new-price>NEW</x-slot></x-bandit>',
    ));

    $this->visit('/plan')->assertSee('NEW')->assertDontSee('OLD');
    $this->visit('/plan-inline')->assertSee('NEW')->assertDontSee('OLD');
});

it('does not escape or recompile the slot', function () {
    $this->app['router']->middleware('web')->get('/raw', fn () => Blade::render(
        '<x-bandit name="hero"><x-slot:b><b>@{{ raw }}</b></x-slot></x-bandit>',
    ));

    $this->visit('/raw')->assertSee('<b>{{ raw }}</b>', false);
});

it('renders the fallback slot of an unknown experiment', function () {
    Exceptions::fake();
    $this->app['router']->middleware('web')->get('/unknown', fn () => Blade::render(
        '<x-bandit name="nope" fallback="plain"><x-slot:plain>PLAIN</x-slot><x-slot:fancy>FANCY</x-slot></x-bandit>',
    ));

    $this->visit('/unknown')->assertSee('PLAIN')->assertDontSee('FANCY');
});

it('leaves impressions to the browser in client mode', function () {
    $this->reconfigure(['bandit.impressions' => 'client']);

    $this->visit('/component')->assertSee('<template data-bandit-impression="hero.b"></template>BBB', false);
    $this->visit('/directive')->assertSee('<template data-bandit-impression="hero.b"></template>BBB', false);

    expect($this->stats('b')['impressions'])->toBe(0);
});

it('emits no marker in server mode', function () {
    $this->visit('/component')->assertDontSee('data-bandit-impression', false);
});

it('renders nothing but the slot in server mode', function () {
    expect(trim($this->visit('/component')->getContent()))->toBe('BBB')
        ->and(Bandit::marker('hero', 'b'))->toBe('')
        ->and(Bandit::marker('hero'))->toBe('');
});

it('marks the variant it is given, or the visitor\'s own', function () {
    $this->reconfigure(['bandit.impressions' => 'client']);
    $this->app['router']->middleware('web')->get('/markers', fn () => Bandit::marker('hero', 'c').'|'.Bandit::marker('hero'));

    $this->visit('/markers', ['hero' => 'b'])->assertContent(
        '<template data-bandit-impression="hero.c"></template>|<template data-bandit-impression="hero.b"></template>',
    );
});
