<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

/**
 * Kinds of sites a brief is gathered for (docs/site-brief.md, 1а): one source for the questions, the card, the look and the check.
 *
 *   need    what the site cannot be made without: [fields — any of them is enough, level, why]
 *             must — never without it; none — the person may say there is none, then it is told in the end; ask — asked once, then made without it
 *   useful  worth asking, never waited for
 *   skip    never asked; taken when the person says it himself
 *   action  the main action when nobody has named one
 *   open    personal: what of it everybody will see is told before it is published, and what only a file of the person says of him is not taken
 *   common  what every site of the kind has anyway, beginnings of words: such a thing is not an idea of its own (pages.own)
 *   limit   what a quick site has no answer to: needs — [code => words], goods — more of them are too many; then the person is told of the Platform
 *
 * «other» is not worse than the rest: the model names the kind in words and says by itself what is needed and what is out of place
 * (`needs`, `skips` of the brief).
 */
final class SiteKinds
{
    public const OTHER = 'other';
    private const CONTACT = ['contact.phone', 'contact.email', 'contact.messenger'];

    /** The border of a shop, a decision of the owner: changed here, the number also by params cmsAi.siteShopGoods. */
    private const SHOP = ['goods' => 30, 'needs' => ['cart' => 'корзина', 'payment' => 'оплата на сайте', 'stock' => 'остатки', 'import' => 'выгрузка из учётной системы', 'variants' => 'варианты товара']];

    private const ALL = [
        'resume' => ['common' => ['хронолог', 'таймлайн', 'лента', 'линия', 'шкала', 'опыт', 'навык'], 'title' => 'Резюме', 'need' => [[['about.what'], 'must', 'кто вы и чем занимаетесь'], [['content.experience', 'content.works'], 'must', 'опыт или работы: без них страница пустая'],
            [['contact.email', 'contact.messenger', 'contact.phone'], 'must', 'куда вам писать: хватит почты или мессенджера']],
            'useful' => ['about.name', 'content.skills', 'content.education', 'photos'], 'skip' => ['contact.address', 'contact.hours', 'content.services', 'content.goods', 'content.reviews', 'content.program', 'content.date'],
            'action' => 'write', 'open' => true, 'blocks' => 'кто это и что умеет; опыт по годам; работы, навыки, образование — только что есть; как написать', 'tone' => 'от первого лица, спокойно и точно; это страница человека, а не компании: без «Заказать», «Наши услуги» и прайса'],
        'portfolio' => ['common' => ['галере', 'сетка', 'фильтр', 'слайдер', 'карточк', 'лента'], 'title' => 'Портфолио', 'need' => [[['about.what'], 'must', 'чем вы занимаетесь'], [['content.works'], 'must', 'сами работы: файлы или ссылки'],
            [self::CONTACT, 'must', 'как с вами связаться']],
            'useful' => ['about.name', 'about.audience', 'photos'], 'skip' => ['contact.address', 'contact.hours', 'content.reviews', 'content.goods', 'content.program', 'content.date'],
            'action' => 'look', 'open' => true, 'blocks' => 'работы — главное и сразу, у каждой год и роль, если названы; кто автор; как связаться', 'tone' => 'коротко, работы говорят сами; подписи вместо рекламных слов'],
        'company' => ['common' => ['прайс', 'калькулят', 'этап', 'шаги', 'схема работы', 'карточк', 'преимущ'], 'title' => 'Сайт компании', 'need' => [[['about.what'], 'must', 'чем занимается компания'], [self::CONTACT, 'must', 'телефон, почта или мессенджер: без связи сайт не приведёт клиентов']],
            'useful' => ['about.name', 'content.services', 'about.different', 'contact.address', 'photos'], 'skip' => ['content.experience', 'content.education', 'content.program', 'content.date'],
            'action' => 'request', 'open' => false, 'blocks' => 'что делаете и для кого; услуги и цены, если названы; почему вам верить — только из слов человека; как начать', 'tone' => 'как говорит хозяин дела: глаголами, с подробностями'],
        'venue' => ['common' => ['шкала', 'часы', 'меню', 'карта', 'расписан', 'график', 'прайс'], 'title' => 'Заведение', 'need' => [[['about.what'], 'must', 'что это за место'], [self::CONTACT, 'must', 'телефон, почта или мессенджер'],
            [['contact.address'], 'none', 'адрес, чтобы гости доехали'], [['contact.hours'], 'none', 'часы работы, чтобы не приехали к закрытой двери']],
            'useful' => ['about.name', 'content.goods', 'content.services', 'photos'], 'skip' => ['content.experience', 'content.education', 'content.program', 'content.date'],
            'action' => 'come', 'open' => false, 'blocks' => 'что это за место; что здесь есть и почём; где это и когда открыто; как пройти', 'tone' => 'по-соседски, про вкус, запах, вид'],
        'shop' => ['common' => ['каталог', 'карточк', 'фильтр', 'витрин', 'прайс', 'сетка'], 'title' => 'Магазин', 'need' => [[['about.what'], 'must', 'что вы продаёте'], [['content.goods'], 'must', 'хотя бы несколько товаров'], [self::CONTACT, 'must', 'как у вас заказывают: телефон, почта или мессенджер']],
            'useful' => ['about.name', 'content.facts', 'photos', 'contact.address'], 'skip' => ['content.experience', 'content.education', 'content.program', 'content.date'],
            'limit' => self::SHOP, 'action' => 'order', 'open' => false, 'blocks' => 'товары с фото и ценами — сразу; как заказать и получить; ответы на вопросы. Без корзины и оплаты: заказ по связи', 'tone' => 'предметно: из чего, какого размера, сколько стоит'],
        'event' => ['common' => ['расписан', 'программ', 'таймлайн', 'хронолог', 'отсчет', 'обратный', 'карта', 'шкала'], 'title' => 'Событие', 'need' => [[['about.what'], 'must', 'что за событие'], [['content.date'], 'must', 'когда оно'], [['contact.address'], 'none', 'где оно, чтобы гости доехали'],
            [self::CONTACT, 'ask', 'кому ответить или задать вопрос']],
            'useful' => ['content.program', 'about.audience', 'photos'], 'skip' => ['contact.hours', 'content.services', 'content.goods', 'content.reviews', 'content.experience', 'content.education'],
            'action' => 'come', 'open' => true, 'blocks' => 'что, когда и где — первым экраном; программа по времени; как добраться; кому ответить', 'tone' => 'как приглашение: лично и ясно'],
        self::OTHER => ['common' => ['хронолог', 'таймлайн', 'расписан', 'галере', 'карточк', 'слайдер', 'лента', 'шкала', 'карта'], 'title' => 'Другой сайт', 'need' => [[['about.what'], 'must', 'о чём сайт'], [['goal.action', 'goal.words'], 'ask', 'что посетитель должен сделать']],
            'useful' => ['about.name', 'photos'], 'skip' => [], 'action' => 'look', 'open' => true, 'blocks' => 'из предмета сайта: что посетитель хочет узнать первым, вторым, последним', 'tone' => 'как говорят об этом люди, для которых сайт'],
    ];

    /** @return array<string, string> needs of a site of any kind a quick site does not cover, for the scheme of the brief */
    public static function beyond(): array
    {
        return array_merge(...array_values(array_map(static fn(array $k) => $k['limit']['needs'] ?? [], self::ALL)));
    }

    /** Kinds that tell of a person. @return string[] */
    public static function personal(): array
    {
        return array_keys(array_filter(self::ALL, static fn(array $k) => $k['open']));
    }

    /** @return string[] */
    public static function codes(): array
    {
        return array_keys(self::ALL);
    }

    /**
     * The rules of the kind, for «other» — with what the model has named: at most three needs above the common ones, each is asked once;
     * a need wins over a skip.
     *
     * @param string[] $needs
     * @param string[] $skips
     */
    public static function of(string $kind, array $needs = [], array $skips = []): array
    {
        $rules = self::ALL[$kind];
        if ($kind === self::OTHER) {
            foreach (array_slice($needs, 0, 3) as $field) {
                $rules['need'][] = [[$field], 'ask', SiteBrief::title($field)];
            }
            $wanted = array_merge(...array_column($rules['need'], 0));
            $rules['skip'] = array_values(array_diff($skips, $wanted));
        }
        return $rules;
    }
}
