<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use Yii;

/**
 * The look of a site chosen by the program (docs/site-brief.md, 3): the first screen, a pair of fonts, the direction of colour, the
 * order of blocks, the footer, one motion and the manner of its pictures (or, when there can be none, the way its subject is drawn by code). A model left to itself makes the same page for everybody; here the choice looks back at the
 * last sites of the installation and keeps away from them. The model gets the result only, never what it was compared with.
 *
 * pick() is pure. choose() keeps the last looks in one row of the installation, held for the transaction: two sites made at once are not
 * alike either. A look has no name of a project, and drop() takes away its number.
 */
final class SiteLook
{
    public const TABLE = '{{%cms_ai_site_look}}';
    public const AXES = ['hero', 'fonts', 'palette', 'order', 'footer', 'motion', 'manner', 'drawing'];
    public const MOODS = ['calm', 'loud', 'strict', 'warm', 'classic', 'tech', 'playful', 'fresh'];
    /** How many of the last sites are looked at, and for how many of them a value is not repeated while there is another. */
    public const RECENT = 12;
    private const REST = ['hero' => 6, 'fonts' => 10, 'palette' => 5, 'order' => 3, 'footer' => 1, 'motion' => 2, 'manner' => 4, 'drawing' => 3];
    private const TRIES = 400;

    /**
     * shape — what the check measures: where the main picture is about the heading (skeeks-ai-runner, page-probe.mjs, shape):
     * none, right, left, cover, below, above, row, over. photo: true — only with pictures, false — made for a page without them. not — kinds it is out of place for.
     */
    private const HERO = [
        'split' => ['shape' => 'right', 'photo' => true, 'say' => 'заголовок и действие слева, фото справа в край экрана, доли неравные: 2 к 3'],
        'mirror' => ['shape' => 'left', 'photo' => true, 'say' => 'высокое фото слева в край экрана, текст справа внизу, над ним воздух'],
        'cover' => ['shape' => 'cover', 'photo' => true, 'say' => 'фото на весь первый экран, заголовок поверх него на спокойном месте, под буквами мягкое затемнение'],
        'band' => ['shape' => 'below', 'photo' => true, 'say' => 'заголовок во всю ширину одной-двумя строками, под ним низкая широкая полоса фото от края до края'],
        'stage' => ['shape' => 'below', 'photo' => true, 'say' => 'всё по центру: короткий заголовок, строка, действие, ниже одно фото уже текста экрана, как на сцене'],
        'window' => ['shape' => 'above', 'photo' => true, 'say' => 'сверху широкое фото больше половины экрана, под ним заголовок крупно и действие в той же строке'],
        'trio' => ['shape' => 'row', 'photo' => true, 'say' => 'заголовок сверху, под ним ряд из трёх высоких узких фото разной высоты'],
        'poster' => ['shape' => 'over', 'photo' => true, 'say' => 'афиша: огромный заголовок наезжает на край фото, часть букв на фото, часть на фоне'],
        'letters' => ['shape' => 'none', 'photo' => false, 'say' => 'только буквы: одна мысль огромным кеглем на весь экран, действие внизу; фото начинаются со второго экрана'],
        'thing' => ['shape' => 'none', 'photo' => false, 'say' => 'сразу само содержание: короткий заголовок и под ним строки главного списка — работы, цены, программа или опыт'],
        'halves' => ['shape' => 'none', 'photo' => false, 'say' => 'два цветных поля: в большом заголовок, в узком — то, что нужно прямо сейчас: как связаться, где, когда'],
        'letter' => ['shape' => 'none', 'photo' => false, 'say' => 'письмо: узкая колонка живого текста крупным кеглем, заголовок — его первая фраза, подпись внизу', 'not' => ['shop']],
        'table' => ['shape' => 'none', 'photo' => false, 'say' => 'заголовок и крупная таблица фактов рядом: строка — вопрос посетителя, ответ большими буквами'],
    ];

    /** [heading, text, moods, css2 families]: Google Fonts with Cyrillic; every address is checked by tests/site-look.php --net. */
    private const FONTS = [
        'unbounded-golos' => ['Unbounded', 'Golos Text', ['loud', 'tech', 'playful'], 'Unbounded:wght@400;700&family=Golos+Text:wght@400;600'],
        'oswald-ptserif' => ['Oswald', 'PT Serif', ['strict', 'loud'], 'Oswald:wght@400;600&family=PT+Serif:wght@400;700'],
        'playfair-commissioner' => ['Playfair Display', 'Commissioner', ['classic', 'warm'], 'Playfair+Display:wght@400;700&family=Commissioner:wght@400;600'],
        'cormorant-jost' => ['Cormorant', 'Jost', ['classic', 'calm', 'fresh'], 'Cormorant:wght@400;600&family=Jost:wght@400;600'],
        'prata-manrope' => ['Prata', 'Manrope', ['classic', 'calm', 'fresh'], 'Prata&family=Manrope:wght@400;700'],
        'yeseva-onest' => ['Yeseva One', 'Onest', ['warm', 'loud'], 'Yeseva+One&family=Onest:wght@400;600'],
        'literata-literata' => ['Literata', 'Literata', ['calm', 'classic'], 'Literata:wght@400;700'],
        'alegreya-alegreyasans' => ['Alegreya', 'Alegreya Sans', ['warm', 'classic'], 'Alegreya:wght@400;700&family=Alegreya+Sans:wght@400;700'],
        'vollkorn-rubik' => ['Vollkorn', 'Rubik', ['warm'], 'Vollkorn:wght@400;700&family=Rubik:wght@400;600'],
        'spectral-ibmsans' => ['Spectral', 'IBM Plex Sans', ['calm', 'strict', 'fresh'], 'Spectral:wght@400;600&family=IBM+Plex+Sans:wght@400;600'],
        'oldstandard-ptsans' => ['Old Standard TT', 'PT Sans', ['classic', 'strict'], 'Old+Standard+TT:wght@400;700&family=PT+Sans:wght@400;700'],
        'bitter-sofia' => ['Bitter', 'Sofia Sans', ['strict', 'warm'], 'Bitter:wght@400;700&family=Sofia+Sans:wght@400;600'],
        'piazzolla-golos' => ['Piazzolla', 'Golos Text', ['classic', 'loud'], 'Piazzolla:wght@400;700&family=Golos+Text:wght@400;600'],
        'podkova-raleway' => ['Podkova', 'Raleway', ['warm', 'playful', 'fresh'], 'Podkova:wght@400;700&family=Raleway:wght@400;600'],
        'forum-commissioner' => ['Forum', 'Commissioner', ['calm', 'classic', 'fresh'], 'Forum&family=Commissioner:wght@400;600'],
        'philosopher-ysabeau' => ['Philosopher', 'Ysabeau', ['calm', 'warm', 'fresh'], 'Philosopher:wght@400;700&family=Ysabeau:wght@400;600'],
        'russo-exo' => ['Russo One', 'Exo 2', ['tech', 'loud'], 'Russo+One&family=Exo+2:wght@400;600'],
        'dela-manrope' => ['Dela Gothic One', 'Manrope', ['loud', 'playful'], 'Dela+Gothic+One&family=Manrope:wght@400;700'],
        'rubik-rubik' => ['Rubik', 'Rubik', ['playful', 'tech', 'fresh'], 'Rubik:wght@400;800'],
        'geologica-literata' => ['Geologica', 'Literata', ['calm', 'tech', 'fresh'], 'Geologica:wght@300;700&family=Literata:wght@400;700'],
        'sofiacond-ptserif' => ['Sofia Sans Extra Condensed', 'PT Serif', ['strict', 'loud'], 'Sofia+Sans+Extra+Condensed:wght@500;800&family=PT+Serif:wght@400;700'],
        'firacond-spectral' => ['Fira Sans Condensed', 'Spectral', ['strict', 'tech'], 'Fira+Sans+Condensed:wght@500;700&family=Spectral:wght@400;600'],
        'robotoslab-inter' => ['Roboto Slab', 'Inter Tight', ['strict', 'tech'], 'Roboto+Slab:wght@400;700&family=Inter+Tight:wght@400;600'],
        'tenor-ptsans' => ['Tenor Sans', 'PT Sans', ['calm', 'classic', 'fresh'], 'Tenor+Sans&family=PT+Sans:wght@400;700'],
        'oranienbaum-onest' => ['Oranienbaum', 'Onest', ['classic', 'loud'], 'Oranienbaum&family=Onest:wght@400;600'],
        'comfortaa-nunito' => ['Comfortaa', 'Balsamiq Sans', ['playful', 'warm', 'fresh'], 'Comfortaa:wght@400;700&family=Balsamiq+Sans:wght@400;700'],
        'alumni-commissioner' => ['Alumni Sans', 'Commissioner', ['strict', 'loud'], 'Alumni+Sans:wght@400;700&family=Commissioner:wght@400;600'],
        'tektur-golos' => ['Tektur', 'Golos Text', ['tech'], 'Tektur:wght@400;700&family=Golos+Text:wght@400;600'],
        'serif4-montserrat' => ['Source Serif 4', 'Montserrat', ['calm', 'strict', 'fresh'], 'Source+Serif+4:wght@400;700&family=Montserrat:wght@400;600'],
        'gabriela-jost' => ['Gabriela', 'Jost', ['warm', 'playful', 'fresh'], 'Gabriela&family=Jost:wght@400;600'],
    ];

    /** dark — the tone of the ground; hue — the direction a sample may point to. */
    private const PALETTE = [
        'paper-ink' => ['dark' => false, 'hue' => 'neutral', 'moods' => ['calm', 'strict', 'classic', 'fresh'], 'say' => 'холодная белая бумага, почти чёрные чернила, один насыщенный цвет только на действии'],
        'fir' => ['dark' => true, 'hue' => 'green', 'moods' => ['calm'], 'say' => 'глубокая хвоя фоном, светлый текст, цвет лишайника на действии'],
        'cobalt' => ['dark' => false, 'hue' => 'blue', 'moods' => ['tech', 'loud', 'strict'], 'say' => 'чистый кобальт большими полями рядом с белым, без градиентов'],
        'berry' => ['dark' => false, 'hue' => 'red', 'moods' => ['warm', 'playful', 'classic'], 'say' => 'спелая ягода и бледно-розовый, тёмный текст с вишнёвым оттенком'],
        'sunflower' => ['dark' => false, 'hue' => 'yellow', 'moods' => ['loud', 'playful', 'warm'], 'say' => 'жёлтое поле во весь экран и чёрный текст, белое только внутри блоков'],
        'night' => ['dark' => true, 'hue' => 'blue', 'moods' => ['strict', 'tech', 'calm'], 'say' => 'ночной синий фон, серо-голубой текст, тёплый огонёк на действии'],
        'clay' => ['dark' => false, 'hue' => 'orange', 'moods' => ['warm', 'classic'], 'say' => 'обожжённая глина полем, светлый песок, текст цвета мокрой земли'],
        'mint' => ['dark' => false, 'hue' => 'green', 'moods' => ['calm', 'playful', 'tech', 'fresh'], 'say' => 'светлая мята и тёмная бутылочная зелень, без бежевого'],
        'plum' => ['dark' => true, 'hue' => 'violet', 'moods' => ['classic', 'loud'], 'say' => 'тёмная слива фоном, сливочный текст, горчица точками'],
        'steel' => ['dark' => false, 'hue' => 'neutral', 'moods' => ['strict', 'tech'], 'say' => 'светлая сталь, графит, сигнальный оранжевый только там, где нажимают'],
        'lilac' => ['dark' => false, 'hue' => 'violet', 'moods' => ['playful', 'calm'], 'say' => 'бледная сирень и густой фиолетовый текст, лимонный на действии'],
        'coal' => ['dark' => true, 'hue' => 'neutral', 'moods' => ['loud', 'strict'], 'say' => 'тёплый уголь, белый текст, одно большое цветное поле из предмета сайта'],
        'sea' => ['dark' => false, 'hue' => 'blue', 'moods' => ['calm', 'fresh'], 'say' => 'морская вода и мокрый песок, действие — цвета буя'],
        'dew' => ['dark' => false, 'hue' => 'green', 'moods' => ['fresh', 'calm'], 'say' => 'утренний туман почти белым фоном, прохладная речная зелень полями, тёмно-зелёный текст, рассветный розово-оранжевый на действии'],
        'sky' => ['dark' => false, 'hue' => 'blue', 'moods' => ['fresh', 'calm', 'playful'], 'say' => 'чистое утреннее небо светлым полем, белый рядом, тёмно-синий текст, коралловый на действии'],
        'honey' => ['dark' => false, 'hue' => 'yellow', 'moods' => ['warm', 'calm', 'classic'], 'say' => 'гречишный мёд большим полем, топлёное молоко рядом, каштановый текст, вишня на действии'],
        'tomato' => ['dark' => false, 'hue' => 'red', 'moods' => ['loud', 'playful', 'warm'], 'say' => 'томатный красный полями, белый и тёмно-зелёный, без кремового'],
    ];

    private const ORDER = [
        'stream' => 'одна колонка по центру, блоки разной высоты, между ними много воздуха',
        'fields' => 'поля во всю ширину сменяют цвет, внутри каждого своя сетка',
        'rail' => 'узкая левая колонка с названиями блоков, содержание справа, линия общая на всю страницу',
        'shift' => 'блоки по очереди сдвинуты к левому и правому краю, ширина у каждого своя',
        'mosaic' => 'главный блок — плитки разного размера впритык, остальное строками',
        'ledger' => 'строки во всю ширину: слева название, справа ответ; фото — отдельной широкой полосой',
        'big-small' => 'один огромный блок, потом два мелких рядом, и так до конца',
        'sticky' => 'заголовок блока прилипает слева, пока справа идёт его содержание',
        'deck' => 'каждый блок — почти целый экран с одной мыслью',
        'magazine' => 'две неравные колонки: основной текст и заметки на полях с фото и фактами',
        'proof-first' => 'сразу после первого экрана самое убедительное: работы, цены или программа, рассказ — в конце',
        'question' => 'блоки — вопросы посетителя его словами, ответ сразу под вопросом, каждый в своём строении',
    ];
    private const FOOTER = [
        'name' => 'огромное имя во всю ширину, над ним одна строка связи',
        'line' => 'одна тонкая строка: имя, связь, документы',
        'action' => 'подвал — это последнее действие: крупная кнопка или номер, мелкие строки под ней',
        'map' => 'слева всё, чтобы найти или написать, справа список страниц',
        'note' => 'короткая фраза от человека или места и подпись, ниже документы',
        'colour' => 'цветное поле другого тона, в нём две колонки разной ширины',
        'edge' => 'содержимое прижато к правому краю, левая часть пустая и цветная',
    ];
    private const MOTION = [
        'curtain' => 'при открытии весь первый экран раскрывается шторкой контрастного цвета',
        'draw' => 'крупная линия или контур предмета рисуется при открытии через заметную часть экрана (SVG, stroke-dashoffset)',
        'lift' => 'фото или главный блок выезжает снизу из-за линии, текст уже стоит',
        'words' => 'слова заголовка встают на место по очереди, быстро',
        'zoom' => 'фото первого экрана один раз спокойно меняет план: из 1.12 в 1 или обратно, за полторы секунды',
        'colour' => 'фон первого экрана переходит из яркого цвета палитры в основной: разница видна сразу, не из тёмного в тёмный',
        'slide' => 'строка с фактами проезжает один раз и останавливается',
        'mask' => 'фото открывается формой из предмета сайта: круг, арка, срез (clip-path)',
        'count' => 'важная строка — время, цена или дата — перелистывается до настоящего значения',
    ];

    /**
     * The manner of the pictures made for a site (the owner, 25.12.2026: «качественный современный сайт», «человека надо удивить»): one for the whole site, its line
     * stands in every request, so they look as made by one hand. The base is of today; a stylisation (only) is there for a mood that asks for it, or by the word of the person.
     *
     *   moods  what it goes with; while six of the manners that suit the kind have the mood, the choice is among them
     *   photo  looks like a photo: the first for food, drink and materials (food of fit), never beside the photos of the person himself but for a close texture
     *   not    kinds where it would pass for the real thing: goods of a shop, works of a portfolio
     */
    private const MANNER = [
        'still' => ['title' => 'предметная съёмка', 'moods' => ['strict', 'tech', 'loud', 'classic', 'warm'], 'photo' => true, 'not' => ['shop', 'portfolio'], 'say' => 'одна вещь на чистом цветном фоне, выразительный свет', 'prompt' => 'Contemporary studio photograph, one object on a clean seamless coloured background, sculpted directional light, crisp shadow, premium editorial advertising quality'],
        'texture' => ['title' => 'фактура крупно', 'moods' => ['calm', 'warm', 'strict', 'tech', 'classic', 'fresh'], 'photo' => true, 'say' => 'материал дела вплотную', 'prompt' => 'Macro photograph of the material filling the frame, raking light that brings out its texture, shallow depth of field, rich natural colour'],
        'flatlay' => ['title' => 'раскладка сверху', 'moods' => ['tech', 'strict', 'playful', 'warm', 'fresh'], 'photo' => true, 'not' => ['shop'], 'say' => 'предметы дела на одной поверхности, точный порядок', 'prompt' => 'Top-down photograph, objects and ingredients arranged with precise spacing on one plain surface, soft daylight, modern editorial styling'],
        'scene' => ['title' => 'кинокадр', 'moods' => ['calm', 'warm', 'classic', 'loud', 'fresh'], 'photo' => true, 'not' => ['portfolio'], 'say' => 'предмет или природа в живом свете, без людей и без узнаваемого места', 'prompt' => 'Cinematic photograph with nobody in it: a close scene on a table or an open landscape, natural golden or blue-hour light, shallow depth of field, no interior of a room, no building'],
        'soft3d' => ['title' => 'мягкая 3D-графика', 'moods' => ['playful', 'tech', 'calm', 'loud', 'warm', 'fresh'], 'say' => 'объёмные простые формы, матовый материал, мягкий свет', 'prompt' => 'Contemporary soft 3D render, simple rounded shapes, matte tactile materials, large soft light, gentle shadows, clean background'],
        'editorial' => ['title' => 'редакционная иллюстрация', 'moods' => ['strict', 'loud', 'tech', 'playful', 'classic', 'calm', 'fresh'], 'say' => 'плоские крупные формы, смелая композиция', 'prompt' => 'Contemporary flat editorial illustration, bold simplified shapes, confident composition with a lot of space, limited colours, subtle grain'],
        'gouache' => ['title' => 'гуашь с тонкой линией', 'moods' => ['warm', 'calm', 'classic', 'loud', 'strict', 'playful', 'fresh'], 'say' => 'живописные плоскости и тонкий контур', 'prompt' => 'Contemporary gouache illustration with fine ink line, painterly flat planes, atmospheric light, visible paper grain, refined detail'],
        'light' => ['title' => 'цвет и свет', 'moods' => ['calm', 'tech', 'loud', 'strict', 'classic', 'playful', 'warm', 'fresh'], 'say' => 'крупная абстракция: свет, стекло, перетекающий цвет', 'prompt' => 'Large-scale abstract composition of colour and light inspired by the subject, translucent layers, refraction, soft gradients with real depth, no recognisable object needed'],
        'watercolor' => ['title' => 'акварель', 'moods' => ['classic'], 'only' => ['classic'], 'say' => 'по мокрому, много белой бумаги', 'prompt' => 'Loose wet-on-wet watercolour, soft bleeding edges, a lot of untouched white paper, a few precise dark accents'],
        'papercut' => ['title' => 'бумажная аппликация', 'moods' => ['playful'], 'only' => ['playful'], 'say' => 'слои цветной бумаги с настоящими тенями', 'prompt' => 'Layered cut-paper scene, coloured paper with real soft shadows between layers, crisp edges, shot straight on'],
        'riso' => ['title' => 'ризограф', 'moods' => ['playful'], 'only' => ['playful'], 'say' => 'два-три слоя краски со сдвигом и зерном', 'prompt' => 'Risograph print, three spot inks with slight misregistration, coarse grain, overlapping translucent shapes'],
    ];
    /**
     * What the site is about, by the words of the person, and the colours and manners that belong to it (the owner's trials of 26.12.2026: a restorer of furniture had cobalt and shining
     * glass, boats on a river — lilac and lemon). To be unlike the neighbours is worth less than to be to the point: the choice is made inside these lists, a repeat is better than a stranger.
     * abstract — a trade with nothing to show: the only one that gets «цвет и свет» unasked. The words that stand first decide: «бухгалтер для кафе» is not about food.
     */
    private const SUBJECT = [
        'water' => ['find' => '(?<!\\pL)(?:рек[аиеу](?!\\pL)|рекой|речн|озер|мор[еяю](?!\\pL)|морск|байдар|каяк|лод(?:к|оч)|катер|яхт|парус|сплав(?!\\pL*\\s+метал)|рыбал|плаван|бассейн|дайв|серф|сап(?!\\pL)|пляж)',
            'palette' => ['sea', 'mint', 'sky', 'dew', 'paper-ink', 'fir', 'night'], 'manner' => ['scene', 'texture', 'gouache', 'editorial', 'watercolor', 'papercut', 'riso']],
        'wood' => ['find' => '(?<!\\pL)(?:мебел|столяр|плотни|дерев(?!н|ен)|деревян|древес|краснодерев|шпон|паркет|резьб|бревен|бревн|сруб)',
            'palette' => ['clay', 'honey', 'fir', 'coal', 'paper-ink'], 'manner' => ['texture', 'still', 'flatlay', 'scene', 'gouache', 'watercolor']],
        'food' => ['find' => '(?<!\\pL)(?:кофе|кафе|чай(?!к)|чая|хлеб|пекар|пекл|булоч|выпеч|кондитер|десерт|торт|пирог|пирож|шоколад|сыр(?!\\pL|ь)|сыро[вд]|вин[оа](?!\\pL)|винн|пив[оан]|ресторан|бистро|столов|закусоч|еда(?!\\pL)|еды|мясн|мясо|мёд|мед(?!\\pL)|пасек|фрукт|овощ|ягод|специ[ия]|кулинар|повар|пицц|суши)',
            'palette' => ['clay', 'honey', 'tomato', 'berry', 'sunflower', 'fir', 'coal', 'plum', 'paper-ink'], 'manner' => ['still', 'texture', 'flatlay', 'scene', 'gouache', 'editorial', 'watercolor', 'papercut', 'riso']],
        'green' => ['find' => '(?<!\\pL)(?:цвет(?:ы|оч|ов(?!\\pL))|флорист|букет|сад(?!\\pL)|сада|садов|растени|питомник|рассад|ферм|теплиц|ландшафт|оранжере|трав[ыа])',
            'palette' => ['fir', 'mint', 'dew', 'berry', 'honey', 'lilac', 'sunflower', 'paper-ink'], 'manner' => ['texture', 'still', 'flatlay', 'scene', 'gouache', 'editorial', 'watercolor', 'papercut', 'riso']],
        'stone' => ['find' => '(?<!\\pL)(?:камен|камн|плитк|бетон|кирпич|керамик|гончар|глин|мрамор|гранит|стро(?:ит|йк)|кровл|фасад|штукатур|отделк|ремонт(?:\\pL*)\\s+(?:квартир|дом|помещ))',
            'palette' => ['clay', 'steel', 'coal', 'honey', 'paper-ink'], 'manner' => ['texture', 'still', 'flatlay', 'scene', 'gouache', 'editorial']],
        'metal' => ['find' => '(?<!\\pL)(?:металл|кузн|кова[нл]|сварк|сварщ|станк|станоч|станок|слесар|авто(?!р|ном|мат)|машин|мотоцикл|велосипед|двигател|инструмент(?!\\pL*\\s+музык)|электрик|механик)',
            'palette' => ['steel', 'coal', 'night', 'cobalt', 'tomato', 'paper-ink'], 'manner' => ['still', 'texture', 'flatlay', 'scene', 'editorial', 'soft3d']],
        'cloth' => ['find' => '(?<!\\pL)(?:ткан|шить|шью(?!\\pL)|швей|пошив|портн|ателье|вяза|вышив|войлок|шерст|кож(?:а|и|ан)(?!\\pL*\\s*врач)|одежд|обув|сумк)',
            'palette' => ['clay', 'honey', 'berry', 'plum', 'lilac', 'paper-ink'], 'manner' => ['texture', 'still', 'flatlay', 'gouache', 'editorial', 'papercut', 'riso', 'watercolor']],
        'nature' => ['find' => '(?<!\\pL)(?:гор(?:ы|ах|ам|н(?:ы|ол|ая|ое|ый))(?!\\pL*\\s*мастер)|поход|лес(?!\\pL)|леса|лесу|север|снег|снеж|зимник|турист|экскурс|кемпинг|природ)',
            'palette' => ['fir', 'dew', 'sky', 'sea', 'night', 'paper-ink'], 'manner' => ['scene', 'texture', 'gouache', 'editorial', 'watercolor', 'papercut', 'riso']],
        'animals' => ['find' => '(?<!\\pL)(?:собак|собач|щен[ок]|кошк|кошач|кот(?:а|ов|ят)|питомц|ветеринар|груминг|лошад|конюш|животн)',
            'palette' => ['clay', 'honey', 'mint', 'sky', 'sunflower', 'paper-ink'], 'manner' => ['gouache', 'editorial', 'soft3d', 'texture', 'watercolor', 'papercut', 'riso']],
        'children' => ['find' => '(?<!\\pL)(?:дет(?:и|ей|ск|ям|ьми)|ребен|ребён|малыш|игруш|школьник)',
            'palette' => ['sunflower', 'tomato', 'mint', 'sky', 'lilac', 'berry'], 'manner' => ['soft3d', 'editorial', 'gouache', 'flatlay', 'papercut', 'riso']],
        'abstract' => ['find' => '(?<!\\pL)(?:психолог|психотерап|коуч|юри(?:ст|дич)|адвокат|нотариус|бухгалт|аудит|консалт|консульт|программист|разработк|айти|it(?!\\pL)|аналитик|маркет(?!плейс)|страхов|финанс|переводчи|музык|танц|йог[аи]|медитац|дизайнер(?!\\pL*\\s+(?:мебел|интерьер|одежд)))',
            'palette' => null, 'manner' => ['light', 'editorial', 'soft3d', 'gouache', 'still', 'texture', 'watercolor', 'papercut', 'riso']],
    ];
    /** What no picture has, whatever the manner is. */
    public const NEVER = 'Nobody in the picture, not even far away: no people, no faces, no hands. ' . self::NOTHING;
    /** The same of a drawn manner: people are a part of a view, never somebody. Which ones may be named is decided by the executor (skeeks-ai-runner, site-pictures.mjs, forbidden). */
    private const FIGURES = 'People only if the subject names them, and only as small anonymous figures far away or from behind, without faces; otherwise nobody. No portraits, no hands close up. ' . self::NOTHING;
    private const NOTHING = 'No text, letters, numbers, logos or watermarks. No recognisable real building or brand.';

    /**
     * How the subject of a site that can have no pictures is drawn by the code of the page (SVG), an answer of the owner of 25.12.2026. floor — the least part
     * of the first screen it touches, in cells of 24 px on 1440 by 900 (skeeks-ai-runner, page-probe.mjs, cells): thin ways are measured by less.
     */
    private const DRAWING = [
        'line' => ['floor' => 8, 'title' => 'одной линией', 'say' => 'одна линия: контур предмета непрерывным толстым штрихом в 5–8 px, без заливки, крупно — на половину экрана'],
        'scheme' => ['floor' => 8, 'title' => 'схемой', 'say' => 'схема, как в хорошей инструкции: предмет из простых частей во всю ширину своего места, части крупные; подписи — только сведения из брифа'],
        'pattern' => ['floor' => 12, 'title' => 'узором', 'say' => 'узор: один маленький мотив предмета повторяется через pattern и заполняет целое поле первого экрана'],
        'cutout' => ['floor' => 12, 'title' => 'вырезками из цветной бумаги', 'say' => 'вырезки из цветной бумаги: крупные плоские пятна без обводки ложатся друг на друга, три-четыре цвета палитры'],
        'horizon' => ['floor' => 12, 'title' => 'силуэтом на горизонте', 'say' => 'горизонт: силуэт во всю ширину по нижнему краю первого экрана, почти одним цветом, с редкими яркими точками'],
    ];

    /** @return array<string, string[]> the values of every axis */
    public static function values(): array
    {
        return ['hero' => array_keys(self::HERO), 'fonts' => array_keys(self::FONTS), 'palette' => array_keys(self::PALETTE), 'order' => array_keys(self::ORDER), 'footer' => array_keys(self::FOOTER), 'motion' => array_keys(self::MOTION), 'manner' => array_keys(self::MANNER), 'drawing' => array_keys(self::DRAWING)];
    }

    /** The subject of a site: the first of these texts that names one, in it — the one named first; '' — nothing known. @param string[] $texts */
    public static function subject(array $texts): string
    {
        foreach ($texts as $text) {
            $first = [];
            foreach (self::SUBJECT as $code => $subject) {
                if (preg_match('/' . $subject['find'] . '/iu', $text, $m, PREG_OFFSET_CAPTURE)) {
                    $first[$code] = $m[0][1];
                }
            }
            if ($first) {
                asort($first);
                return (string)array_key_first($first);
            }
        }
        return '';
    }

    /** Palettes to the point: of the subject, then of the mood; what the person has named himself — the tone, the hue — is stronger than both. @return string[] */
    private static function colours(array $for): array
    {
        $moods = $for['moods'] ?? [];
        $list = array_filter(self::PALETTE, static fn(array $p) => ($for['tone'] ?? '') === '' || $p['dark'] === ($for['tone'] === 'dark'));
        $list = array_filter($list, static fn(array $p) => ($for['hue'] ?? '') === $p['hue']) ?: $list;
        $list = array_intersect_key($list, array_flip(self::SUBJECT[$for['subject']]['palette'] ?? array_keys($list))) ?: $list;
        if ($moods) {
            // «Спокойно и свежо» is both at once while there are two such. Then warmth and freshness decide: they are colours themselves; and nothing loud for a calm one.
            $main = array_intersect($moods, ['warm', 'fresh']);
            $quiet = static fn(array $p): bool => !in_array('calm', $moods, true) || in_array('loud', $moods, true) || in_array('calm', $p['moods'], true) || !in_array('loud', $p['moods'], true);
            foreach ([
                static fn(array $p): bool => !array_diff($moods, $p['moods']),
                static fn(array $p): bool => (!$main || array_intersect($main, $p['moods'])) && array_intersect($moods, $p['moods']) && $quiet($p),
                static fn(array $p): bool => (bool)array_intersect($main ?: $moods, $p['moods']),
                static fn(array $p): bool => (bool)array_intersect($moods, $p['moods']),
            ] as $suits) {
                $close = array_filter($list, $suits);
                if (count($close) >= 2) {
                    return array_keys($close);
                }
            }
        }
        return array_keys($list);
    }

    /**
     * Values of every axis that suit the site. $for: kind, photos (bool), tone (light, dark, ''), hue, moods, avoid — words the person does not want,
     * fixed — [axis => value] said by the person, motion (bool), made (bool) — pictures are made for the site, own (bool) — it has
     * photos of the person, food (bool) — it is about food, drink or a material, drawing (bool) — it is drawn for by code; without the keys neither is spoken of;
     * subject — a code of SUBJECT or '': colours and manners to the point; without the key — as before there were subjects: so a look already made is judged, or old sites would change their colours.
     *
     * @return array<string, string[]>
     */
    public static function fit(array $for): array
    {
        $fit = self::values();
        if (empty($for['drawing'])) {
            unset($fit['drawing']);
        }
        if (empty($for['made'])) {
            unset($fit['manner']);
        } else {
            $moods = $for['moods'] ?? [];
            $manners = array_filter(self::MANNER, static fn(array $m, string $code) => !in_array($for['kind'] ?? '', $m['not'] ?? [], true) && (empty($for['own']) || empty($m['photo']) || $code === 'texture')
                && (empty($m['only']) || array_intersect($m['only'], $moods)), ARRAY_FILTER_USE_BOTH);
            $enough = 6;
            if (isset($for['subject'])) {
                $manners = $for['subject'] === 'abstract' ? $manners : array_diff_key($manners, ['light' => 1]);
                $manners = array_intersect_key($manners, array_flip(self::SUBJECT[$for['subject']]['manner'] ?? array_keys($manners))) ?: $manners;
                $enough = 3;
            }
            $close = array_filter($manners, static fn(array $m) => array_intersect($m['moods'], $moods));
            $fit['manner'] = array_keys(count($close) >= $enough ? $close : $manners);
        }
        $fit['hero'] = array_keys(array_filter(self::HERO, static fn(array $h) => (!empty($for['made']) ? $h['photo'] : !$h['photo'] || !empty($for['photos'])) && !in_array($for['kind'] ?? '', $h['not'] ?? [], true)));
        $tone = $for['tone'] ?? '';
        $palettes = array_filter(self::PALETTE, static fn(array $p) => $tone === '' || $p['dark'] === ($tone === 'dark'));
        $hue = array_filter($palettes, static fn(array $p) => ($for['hue'] ?? '') === $p['hue']);
        $palettes = $hue ?: $palettes;
        // «Тепло» is not a night blue: a mood named by the person or seen in his words rules the colour while there is enough to choose from.
        $mood = array_filter($palettes, static fn(array $p) => array_intersect($p['moods'], $for['moods'] ?? []));
        $fit['palette'] = isset($for['subject']) ? self::colours($for) : array_keys(count($mood) >= 4 ? $mood : $palettes);
        if (empty($for['photos'])) {
            $fit['motion'] = array_values(array_diff($fit['motion'], ['zoom', 'mask']));
        }
        if (!empty($for['moods'])) {
            $fonts = array_keys(array_filter(self::FONTS, static fn(array $f) => array_intersect($f[2], $for['moods'])));
            // Too few to go round ten sites of one trade: the rest are let in.
            $fit['fonts'] = count($fonts) >= 12 ? $fonts : $fit['fonts'];
        }
        foreach ($for['fixed'] ?? [] as $axis => $value) {
            $fit[$axis] = [$value];
        }
        return $fit;
    }

    /**
     * The least alike to the last looks, the latest first counts more. $avoid — looks of this very site it has had («сделай по-другому»):
     * none of their values is taken while there is another.
     *
     * @param array[] $recent looks, the latest last
     */
    public static function pick(array $for, array $recent, string $seed, array $avoid = []): array
    {
        $fit = self::fit($for);
        $recent = array_slice($recent, -self::RECENT);
        foreach (['manner', 'drawing'] as $axis) {
            if (count($fit[$axis] ?? []) > 1) {
                // The eye sees it first: what was just used is not tried at all, a price would let it through now and then.
                // The latest are left out first and two always remain inside a subject: with few to the point one comes back sooner, a stranger is not taken instead.
                foreach (array_reverse(array_column(array_slice($recent, -self::REST[$axis]), $axis)) as $used) {
                    $fit[$axis] = count($fit[$axis]) > (isset($for['subject']) ? 2 : 1) ? array_values(array_diff($fit[$axis], [$used])) : $fit[$axis];
                }
            }
        }
        $moods = $for['moods'] ?? [];
        $best = null;
        $price = INF;
        for ($try = 0; $try < self::TRIES; $try++) {
            $look = [];
            foreach ($fit as $axis => $values) {
                $look[$axis] = $values[hexdec(substr(sha1($seed . '|' . $try . '|' . $axis), 0, 7)) % count($values)];
            }
            $cost = $moods && !array_intersect(self::PALETTE[$look['palette']]['moods'], $moods) ? 4.0 : 0.0;
            $cost += $moods && isset($look['manner']) && !array_intersect(self::MANNER[$look['manner']]['moods'], $moods) ? 4.0 : 0.0;
            // Two dark sites side by side look like one: a light one next, unless he has asked for a dark one or there is nothing else.
            foreach (array_slice($recent, -2) as $former) {
                $cost += self::PALETTE[$look['palette']]['dark'] && !empty(self::PALETTE[$former['palette'] ?? '']['dark']) ? 30 : 0;
            }
            // Bread, a cup, wood under raking light: nothing drawn makes such an impression. Less than the price of a repeat beside.
            $cost += !empty($for['food']) && isset($look['manner']) && empty(self::MANNER[$look['manner']]['photo']) ? 25.0 : 0.0;
            foreach (array_reverse($recent) as $i => $former) {
                $same = 0;
                foreach (self::AXES as $axis) {
                    if (!isset($look[$axis]) || ($former[$axis] ?? null) !== $look[$axis] || count($fit[$axis]) === 1) {
                        continue;
                    }
                    $same++;
                    $cost += $i < self::REST[$axis] ? 40 : 2 / ($i + 1);
                }
                $cost += $same * $same + ($same > 2 ? 200 : 0);
            }
            foreach ($avoid as $former) {
                foreach (self::AXES as $axis) {
                    $cost += isset($look[$axis]) && ($former[$axis] ?? null) === $look[$axis] && count($fit[$axis]) > 1 ? 300 : 0;
                }
            }
            if ($cost < $price) {
                [$best, $price] = [$look, $cost];
            }
        }
        // null — asked and not needed; a look made before there were pictures has no such keys and gets none by itself.
        return $best + (array_key_exists('made', $for) ? ['manner' => null, 'drawing' => null] : []);
    }

    /** The choice for a project, kept among the last ones; the caller is in a transaction. A new choice of the project takes the place of its former one. */
    public static function choose(int $site, int $project, array $for, array $avoid): array
    {
        $db = Yii::$app->db;
        // The row is taken for writing at once: INSERT IGNORE would share it, and two who share it wait for each other in the next line (1213).
        $db->createCommand('INSERT INTO ' . self::TABLE . ' (site_id, recent) VALUES (:s, \'[]\') ON DUPLICATE KEY UPDATE site_id = VALUES(site_id)', [':s' => $site])->execute();
        // A locking read: it sees what the one before has written, whatever the snapshot of this transaction is.
        $recent = json_decode((string)$db->createCommand('SELECT recent FROM ' . self::TABLE . ' WHERE site_id = :s FOR UPDATE', [':s' => $site])->queryScalar(), true) ?: [];
        $others = array_values(array_filter($recent, static fn(array $r) => ($r['project'] ?? null) !== $project));
        $look = self::pick($for, array_column($others, 'look'), $project . '|' . count($avoid), $avoid);
        $others[] = ['project' => $project, 'look' => $look];
        $db->createCommand()->update(self::TABLE, ['recent' => json_encode(array_slice($others, -2 * self::RECENT), JSON_THROW_ON_ERROR)], ['site_id' => $site])->execute();
        return $look;
    }

    /** A project removed for good: its look stays among the last ones without its number. */
    public static function drop(int $site, int $project): void
    {
        $db = Yii::$app->db;
        $db->transaction(static function () use ($db, $site, $project): void {
            $json = $db->createCommand('SELECT recent FROM ' . self::TABLE . ' WHERE site_id = :s FOR UPDATE', [':s' => $site])->queryScalar();
            $recent = array_map(static fn(array $r) => ($r['project'] ?? null) === $project ? ['project' => null] + $r : $r, json_decode((string)$json, true) ?: []);
            $json !== false && $db->createCommand()->update(self::TABLE, ['recent' => json_encode($recent, JSON_THROW_ON_ERROR)], ['site_id' => $site])->execute();
        });
    }

    /** A manner in words and in the line of every request for a picture. figures — small people may be named. @return array{code: string, photo: bool, figures: bool, say: string, prompt: string} */
    public static function manner(string $code): array
    {
        $manner = self::MANNER[$code];
        return ['code' => $code, 'photo' => !empty($manner['photo']), 'figures' => empty($manner['photo']), 'say' => $manner['title'] . ': ' . $manner['say'], 'prompt' => $manner['prompt'] . '. ' . (empty($manner['photo']) ? self::FIGURES : self::NEVER)];
    }

    /** The look in words for the model and in facts for the check: [axis => words], fonts — [heading, text, css], hero — [code, shape], manner — [code, photo, figures, say, prompt — the line of every request for a picture],
     * drawing — [code, floor]; the last two only when there is one. */
    public static function words(array $look): array
    {
        $fonts = self::FONTS[$look['fonts']];
        return ['hero' => ['code' => $look['hero'], 'shape' => self::HERO[$look['hero']]['shape'], 'say' => self::HERO[$look['hero']]['say']],
            'fonts' => ['heading' => $fonts[0], 'text' => $fonts[1], 'css' => '//fonts.googleapis.com/css2?family=' . $fonts[3] . '&display=swap'],
            'palette' => ['say' => self::PALETTE[$look['palette']]['say'], 'dark' => self::PALETTE[$look['palette']]['dark']],
            'order' => self::ORDER[$look['order']], 'footer' => self::FOOTER[$look['footer']], 'motion' => self::MOTION[$look['motion']]]
            + (isset($look['manner']) ? ['manner' => self::manner($look['manner'])] : [])
            + (isset($look['drawing']) ? ['drawing' => ['code' => $look['drawing'], 'floor' => self::DRAWING[$look['drawing']]['floor'], 'say' => self::DRAWING[$look['drawing']]['say']]] : []);
    }

    /** @return array<string, string> code => title: a manner may be named by the person */
    public static function manners(): array
    {
        return array_map(static fn(array $m): string => $m['title'], self::MANNER);
    }

    /** A short name for the card. */
    public static function title(string $axis, string $value): string
    {
        return match ($axis) {
            'fonts' => self::FONTS[$value][0] . (self::FONTS[$value][0] === self::FONTS[$value][1] ? '' : ' и ' . self::FONTS[$value][1]),
            'hero' => self::HERO[$value]['say'], 'palette' => self::PALETTE[$value]['say'],
            'order' => self::ORDER[$value], 'footer' => self::FOOTER[$value], 'manner' => self::MANNER[$value]['title'], 'drawing' => self::DRAWING[$value]['title'], default => self::MOTION[$value],
        };
    }
}
