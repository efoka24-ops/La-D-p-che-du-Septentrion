# Reprise des contenus : format d'échange

L'écran **Reprise** du back-office (rédacteur en chef) importe un lot d'articles de l'ancien site. Deux formats sont acceptés en attendant l'inventaire T004, qui fixera la source définitive :

- **Export WordPress** (`.xml`, Outils › Exporter › Articles). Seuls les articles publiés sont repris, avec leur image mise en avant, leur première catégorie (rubrique), leurs mots-clés et le nom affiché de l'auteur. Le lecteur suit le format WXR 1.2, celui des versions actuelles de WordPress.
- **JSON Lines** (`.jsonl`) : un objet JSON par ligne, décrit ci-dessous. On l'utilise pour toute autre source (base de l'ancien site, tableur, archives saisies à partir des PDF), après une conversion faite une fois pour toutes.

## Champs d'une ligne JSON Lines

| Champ | Obligatoire | Contenu |
|---|---|---|
| `id` | oui | Identifiant d'origine, unique dans la source. Un article déjà importé de la même source n'est jamais recréé. |
| `title` | oui | Titre. Une ligne sans titre est signalée en erreur d'import. |
| `html` | non | Texte en HTML. Il est nettoyé comme un texte collé : scripts, styles, cadres et formulaires sont retirés ; seuls restent les paragraphes, les intertitres, les listes, les citations, les images et la mise en forme de phrase (gras, italique, liens). |
| `lede` | non | Chapeau. S'il manque, le début du premier paragraphe est repris (300 caractères au plus). |
| `date` | non | Date de parution d'origine. ISO 8601 avec fuseau (`2019-05-12T10:30:00+01:00`) ou `AAAA-MM-JJ HH:MM:SS` en heure du Cameroun. L'article paraît à cette date une fois mis en ligne. |
| `url` | non | Ancienne adresse. Une fois l'article en ligne, elle redirige vers sa nouvelle adresse (301), si l'ancien nom de domaine pointe vers le nouveau site. |
| `author` | non | Nom de l'auteur. Un auteur du même nom est réutilisé, sinon il est créé. |
| `section` | non | Nom ou adresse de la rubrique d'origine (`Économie` ou `economie`). Une rubrique inconnue est remplacée par la rubrique par défaut choisie au lancement du lot. |
| `tags` | non | Liste de mots-clés. |
| `image` | non | Adresse de l'image principale (absolue, ou relative à l'adresse de l'ancien site donnée au lancement). |
| `image_caption` | non | Légende de l'image principale. Elle sert aussi de texte alternatif. |
| `image_credit` | non | Crédit. S'il manque, le crédit par défaut du lot s'applique. |
| `paid` | non | `true` pour un article payant. |
| `en` | non | Traduction anglaise d'origine : `{"title": "…", "lede": "…", "html": "…"}`. Sans elle, la page anglaise indique « Article available in French only » et n'est pas indexée. |

Exemple :

```json
{"id":"wp-101","title":"Le coton du Nord retrouve des couleurs","lede":"La campagne 2019 s'annonce meilleure.","html":"<p>Les producteurs de <strong>Garoua</strong> sont confiants.</p>","date":"2019-05-12T10:30:00+01:00","url":"https://ancien-site.cm/2019/05/12/coton-nord/","author":"Aïssatou Bello","section":"Économie","tags":["Coton","Agriculture"],"image":"https://ancien-site.cm/wp-content/uploads/coton.jpg","image_caption":"Champ de coton à Pitoa","paid":true}
```

## Déroulement

1. Le rédacteur en chef envoie le fichier depuis l'écran Reprise, avec le nom de la source, la rubrique par défaut et, s'il le souhaite, le crédit par défaut des images.
2. Le cron importe le lot en tâche de fond, par paquets de 200 articles par minute, sans accès en ligne de commande. Après un arrêt, l'import reprend là où il s'était arrêté. Les images sont téléchargées dans la médiathèque.
3. Chaque article arrive « à vérifier », invisible du public. Un secrétaire de rédaction ou le rédacteur en chef le contrôle dans l'éditeur, puis le marque « vérifié » ou le renvoie avec un motif. Un point bloquant (texte incomplet, image sans légende ni crédit) grise « Marquer vérifié ».
4. Le rédacteur en chef met le lot en ligne : seuls les articles vérifiés paraissent, à leur date d'origine, hors des nouveautés, des plus lus, du RSS et du plan de site d'actualité. Ils figurent dans le plan de site général et dans la recherche.

Si un accès en ligne de commande existe, `php bin/reprise.php` traite toute la file d'import d'un coup, sans attendre le cron.

Limites connues : une ancienne adresse de type `?p=123` ne redirige pas, car seule la partie chemin de l'adresse est prise en compte. Le lecteur WordPress ne lit pas les exports WXR 1.0 et 1.1.
