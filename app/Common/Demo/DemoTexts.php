<?php

declare(strict_types=1);

namespace App\Common\Demo;

/**
 * Textes de démonstration (fictifs, sans personne réelle nommée). Chaque titre reçoit le préfixe
 * « [Démo] » / « [Demo] » : rien ne doit pouvoir passer pour une information réelle.
 */
final class DemoTexts
{
    /** @var array<string, list<array{string, string, string}>> rubrique => [titre FR, titre EN, surtitre] */
    public const TITLES = [
        'politique' => [
            ['Le conseil régional adopte son budget de l’année', 'Regional council adopts its yearly budget', 'Région'],
            ['Les maires du Grand Nord réunis à Maroua', 'Greater North mayors meet in Maroua', 'Communes'],
            ['Décentralisation : un premier bilan à mi-parcours', 'Decentralisation: a mid-term review', 'Analyse'],
            ['Un nouveau plan pour les routes communales', 'A new plan for municipal roads', 'Communes'],
            ['La jeunesse appelée à s’inscrire sur les listes', 'Young people urged to register to vote', 'Élections'],
            ['Le dialogue avec les chefferies traditionnelles relancé', 'Dialogue with traditional chiefdoms resumes', 'Institutions'],
            ['Session budgétaire : les principaux arbitrages', 'Budget session: the key decisions', 'Région'],
            ['Ce que change la nouvelle carte administrative', 'What the new administrative map changes', 'Décryptage'],
            ['Les élus locaux plaident pour plus de moyens', 'Local officials call for more resources', 'Communes'],
            ['Trois questions sur la gouvernance des communes', 'Three questions on municipal governance', 'Entretien'],
        ],
        'economie' => [
            ['Le marché central de Maroua fait peau neuve', 'Maroua’s central market gets a makeover', 'Commerce'],
            ['Coton : la campagne s’annonce prometteuse', 'Cotton: the season looks promising', 'Filières'],
            ['Les prix du mil en légère baisse sur les marchés', 'Millet prices ease slightly at markets', 'Prix'],
            ['Une coopérative d’oignons mise sur la transformation', 'An onion cooperative bets on processing', 'Agriculture'],
            ['Les petites entreprises face au coût de l’énergie', 'Small businesses face energy costs', 'Entreprises'],
            ['Mobile money : les commerçants passent au paiement sans espèces', 'Mobile money: traders go cashless', 'Finance'],
            ['Le budget régional mise sur l’irrigation', 'Regional budget focuses on irrigation', 'Finances publiques'],
            ['Un salon de l’emploi attire des centaines de jeunes', 'A job fair draws hundreds of young people', 'Emploi'],
            ['L’élevage, pilier de l’économie du Septentrion', 'Livestock, a pillar of the northern economy', 'Élevage'],
            ['Des jeunes pousses du numérique s’installent à Garoua', 'Digital start-ups settle in Garoua', 'Innovation'],
        ],
        'societe' => [
            ['La rentrée scolaire sous le signe des effectifs', 'Back to school with crowded classrooms', 'Éducation'],
            ['Un centre de santé ouvre dans un quartier périphérique', 'A health centre opens on the outskirts', 'Santé'],
            ['L’accès à l’eau potable s’améliore dans les villages', 'Access to clean water improves in villages', 'Eau'],
            ['Les femmes leaders d’associations à l’honneur', 'Women association leaders celebrated', 'Portrait'],
            ['Saison des pluies : les quartiers se préparent', 'Rainy season: neighbourhoods get ready', 'Environnement'],
            ['Une bibliothèque mobile sillonne les écoles', 'A mobile library tours schools', 'Éducation'],
            ['Campagne de vaccination dans les districts sanitaires', 'Vaccination drive in health districts', 'Santé'],
            ['Les mototaxis au cœur de la mobilité urbaine', 'Motorbike taxis at the heart of city transport', 'Transports'],
            ['Un programme pour l’insertion des jeunes diplômés', 'A programme to place young graduates', 'Jeunesse'],
            ['Le reboisement mobilise les écoliers', 'Tree planting mobilises schoolchildren', 'Environnement'],
        ],
        'regions' => [
            ['Garoua : la nouvelle route de contournement achevée', 'Garoua: new bypass road completed', 'Nord'],
            ['Mokolo accueille sa foire annuelle', 'Mokolo hosts its annual fair', 'Extrême-Nord'],
            ['Ngaoundéré : le marché à bétail réaménagé', 'Ngaoundéré: cattle market redesigned', 'Adamaoua'],
            ['Kousséri renforce son réseau électrique', 'Kousseri upgrades its power network', 'Extrême-Nord'],
            ['Yagoua : les riziculteurs attendent la récolte', 'Yagoua: rice farmers await the harvest', 'Extrême-Nord'],
            ['Guider inaugure un lycée technique', 'Guider opens a technical high school', 'Nord'],
            ['Meiganga mise sur le tourisme vert', 'Meiganga bets on green tourism', 'Adamaoua'],
            ['Kaélé : un forage pour trois villages', 'Kaélé: one borehole for three villages', 'Extrême-Nord'],
            ['Tibati : la pêche artisanale se modernise', 'Tibati: small-scale fishing modernises', 'Adamaoua'],
            ['Figuil : la cimenterie recrute localement', 'Figuil: the cement plant hires locally', 'Nord'],
        ],
        'international' => [
            ['Bassin du lac Tchad : les pays riverains se concertent', 'Lake Chad basin: riparian states consult', 'Afrique centrale'],
            ['Le commerce transfrontalier avec le Nigeria reprend', 'Cross-border trade with Nigeria resumes', 'Frontières'],
            ['La Cemac discute de l’harmonisation des tarifs', 'CEMAC discusses tariff harmonisation', 'Économie'],
            ['Climat : le Sahel au cœur d’un sommet régional', 'Climate: the Sahel at the centre of a regional summit', 'Environnement'],
            ['Tchad : un corridor routier relie N’Djamena au port', 'Chad: a road corridor links N’Djamena to the port', 'Voisins'],
            ['Les diasporas africaines investissent dans l’immobilier', 'African diasporas invest in property', 'Diaspora'],
            ['Union africaine : les priorités de l’année', 'African Union: the year’s priorities', 'Diplomatie'],
            ['Centrafrique : la route de l’élevage transhumant', 'Central African Republic: the herders’ route', 'Voisins'],
            ['Le prix du blé mondial pèse sur le pain', 'Global wheat prices weigh on bread', 'Monde'],
            ['Coopération universitaire entre pays du Sahel', 'University cooperation across the Sahel', 'Éducation'],
        ],
        'sport' => [
            ['Le club de Garoua remporte le derby du Nord', 'Garoua club wins the northern derby', 'Football'],
            ['Un tournoi de quartier révèle de jeunes talents', 'A neighbourhood tournament reveals young talent', 'Football'],
            ['Lutte traditionnelle : la finale régionale à Maroua', 'Traditional wrestling: regional final in Maroua', 'Lutte'],
            ['Le stade rénové accueille son premier match', 'The renovated stadium hosts its first match', 'Infrastructures'],
            ['Handball féminin : l’équipe régionale qualifiée', 'Women’s handball: regional team qualifies', 'Handball'],
            ['Course hippique : la tradition se perpétue', 'Horse racing: the tradition lives on', 'Hippisme'],
            ['Basket : un camp d’entraînement pour les cadets', 'Basketball: a training camp for juniors', 'Basket'],
            ['Athlétisme : un semi-marathon dans les rues', 'Athletics: a half-marathon through the streets', 'Athlétisme'],
            ['Les écoles de football se structurent', 'Football academies get organised', 'Formation'],
            ['Cyclisme : une étape traverse le Grand Nord', 'Cycling: a stage crosses the Greater North', 'Cyclisme'],
        ],
        'culture' => [
            ['Un festival des arts du Sahel à Ngaoundéré', 'A Sahel arts festival in Ngaoundéré', 'Festival'],
            ['La poterie de Djingliya s’expose', 'Djingliya pottery on display', 'Artisanat'],
            ['Musique : une nouvelle scène à Maroua', 'Music: a new stage in Maroua', 'Musique'],
            ['Le musée régional rouvre ses salles', 'The regional museum reopens its rooms', 'Patrimoine'],
            ['Un recueil de contes peuls réédité', 'A collection of Fulani tales reissued', 'Livres'],
            ['Cinéma : un court métrage tourné à Rhumsiki', 'Cinema: a short film shot in Rhumsiki', 'Cinéma'],
            ['La fête de la musique dans les quartiers', 'Music day across neighbourhoods', 'Événement'],
            ['Les griots, mémoire vivante du Septentrion', 'Griots, living memory of the North', 'Portrait'],
            ['Un atelier de calligraphie pour les jeunes', 'A calligraphy workshop for young people', 'Arts'],
            ['Mode : le pagne revisité par de jeunes créateurs', 'Fashion: young designers reinvent the wrapper', 'Mode'],
        ],
        'tech' => [
            ['La fibre optique arrive dans de nouveaux quartiers', 'Fibre optic reaches new neighbourhoods', 'Réseaux'],
            ['Une application pour suivre les prix des marchés', 'An app to track market prices', 'Applications'],
            ['Solaire : les kits individuels gagnent du terrain', 'Solar: home kits gain ground', 'Énergie'],
            ['Un incubateur numérique ouvre à Maroua', 'A digital incubator opens in Maroua', 'Start-up'],
            ['Cybersécurité : les bons réflexes sur mobile', 'Cybersecurity: good habits on mobile', 'Conseils'],
            ['Des drones pour cartographier les cultures', 'Drones to map crops', 'Agritech'],
            ['L’école numérique équipe ses premières classes', 'The digital school equips its first classrooms', 'Éducation'],
            ['Télémédecine : des consultations à distance', 'Telemedicine: remote consultations', 'Santé'],
            ['Les jeunes codeurs du Nord en compétition', 'Young northern coders compete', 'Formation'],
            ['Paiement mobile : ce qui change pour les usagers', 'Mobile payment: what changes for users', 'Finance'],
        ],
        'opinions' => [
            ['Éditorial : investir dans l’eau, c’est investir dans l’avenir', 'Editorial: investing in water is investing in the future', 'Éditorial'],
            ['Tribune : pour une école plus proche des familles', 'Op-ed: for schools closer to families', 'Tribune'],
            ['Chronique : le marché, miroir de la ville', 'Column: the market, mirror of the city', 'Chronique'],
            ['Éditorial : la route, condition du développement', 'Editorial: roads, a condition for development', 'Éditorial'],
            ['Tribune : les jeunes ont des idées, écoutons-les', 'Op-ed: young people have ideas, let us listen', 'Tribune'],
            ['Chronique : ce que nous apprennent les saisons', 'Column: what the seasons teach us', 'Chronique'],
            ['Éditorial : une presse régionale pour tous', 'Editorial: a regional press for everyone', 'Éditorial'],
            ['Tribune : valoriser les savoir-faire artisanaux', 'Op-ed: valuing craft skills', 'Tribune'],
            ['Chronique : la radio, compagne des soirées', 'Column: radio, companion of the evenings', 'Chronique'],
            ['Courrier des lecteurs : vos réactions de la semaine', 'Letters: your reactions this week', 'Courrier'],
        ],
    ];

    /** @var list<array{string, string}> */
    public const BRIEFS = [
        ['Le pont de la Bénoué rouvert à la circulation après travaux.', 'Benue bridge reopens to traffic after works.'],
        ['Fortes pluies attendues ce soir sur Maroua et ses environs.', 'Heavy rain expected tonight around Maroua.'],
        ['La foire commerciale ouvre ses portes demain à Garoua.', 'The trade fair opens tomorrow in Garoua.'],
        ['Les résultats du concours d’entrée sont affichés.', 'Entrance exam results have been posted.'],
        ['Coupure d’électricité programmée samedi dans deux quartiers.', 'Scheduled power cut on Saturday in two districts.'],
        ['Campagne de dépistage gratuite au centre de santé.', 'Free screening campaign at the health centre.'],
        ['Le marché à bétail fermé lundi pour désinfection.', 'Cattle market closed on Monday for disinfection.'],
        ['Inscriptions ouvertes pour le tournoi inter-quartiers.', 'Registration open for the inter-district tournament.'],
        ['Nouvel horaire pour les bus entre Maroua et Garoua.', 'New timetable for Maroua–Garoua buses.'],
        ['La bibliothèque municipale ouvre aussi le dimanche.', 'The city library now opens on Sundays.'],
    ];

    public static function lede(string $lang, int $n): string
    {
        $fr = [
            'Ce chapeau de démonstration résume l’essentiel en deux phrases. Il donne au lecteur l’envie d’aller plus loin.',
            'Texte fictif, publié pour montrer la mise en page du journal. Le chapeau présente le sujet et son enjeu.',
            'Exemple de chapeau : qui, quoi, où, quand. Le détail suit dans le corps de l’article.',
        ];
        $en = [
            'This demo standfirst sums up the story in two sentences. It makes the reader want to read on.',
            'Fictional text, published to show the newspaper’s layout. The standfirst sets out the topic and what is at stake.',
            'Sample standfirst: who, what, where, when. The details follow in the body.',
        ];

        return ($lang === 'en' ? $en : $fr)[$n % 3];
    }

    /** @return array{blocks: list<array<string, mixed>>} */
    public static function body(string $lang, int $n): array
    {
        $t = $lang === 'en' ? [
            'This is demonstration text. It stands in for a real article so the site’s layout can be checked before launch, and it can be edited or deleted from the back-office.',
            'The second paragraph shows the body type on a comfortable reading column, on a phone as well as on a computer. Paragraphs stay short, as in a daily newspaper.',
            'A demo subheading',
            'The text continues here with a few more sentences, to give an idea of an article’s usual length and of how subheadings and quotes break it up.',
            'A quotation shows how a source’s words are set apart.',
            'Demo source',
            'The last paragraph closes the article. In a real story it would give the next steps or where to find more information.',
        ] : [
            'Ceci est un texte de démonstration. Il remplace un article réel pour vérifier la mise en page du site avant le lancement, et peut être modifié ou supprimé depuis le back-office.',
            'Le deuxième paragraphe montre le corps du texte sur une colonne confortable à lire, sur téléphone comme sur ordinateur. Les paragraphes restent courts, comme dans un quotidien.',
            'Un intertitre de démonstration',
            'La suite du texte continue ici avec quelques phrases de plus, pour donner une idée de la longueur habituelle d’un article et de la façon dont les intertitres et les citations le rythment.',
            'Une citation montre comment les propos d’une source sont mis en valeur.',
            'Source de démonstration',
            'Le dernier paragraphe conclut l’article. Dans un vrai papier, il donnerait les prochaines étapes ou l’endroit où trouver plus d’informations.',
        ];
        $blocks = [
            ['id' => 'p1', 'type' => 'paragraph', 'data' => ['text' => $t[0]]],
            ['id' => 'p2', 'type' => 'paragraph', 'data' => ['text' => $t[1]]],
            ['id' => 'h1', 'type' => 'header', 'data' => ['text' => $t[2], 'level' => 2]],
            ['id' => 'p3', 'type' => 'paragraph', 'data' => ['text' => $t[3]]],
        ];
        if ($n % 2 === 0) {
            $blocks[] = ['id' => 'q1', 'type' => 'quote', 'data' => ['text' => $t[4], 'caption' => $t[5]]];
        }
        $blocks[] = ['id' => 'p4', 'type' => 'paragraph', 'data' => ['text' => $t[6]]];

        return ['blocks' => $blocks];
    }
}
