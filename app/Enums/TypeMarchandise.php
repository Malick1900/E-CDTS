<?php

namespace App\Enums;

/**
 * La nomenclature des marchandises — les 19 types que l'on qualifie ligne par
 * ligne au manifeste (arrêtée avec le porteur du projet le 2026-08-26).
 *
 * **Un type n'est pas une ligne de barème.** C'est ce que l'on désigne ; le
 * tarif se résout ensuite par `type × sens × unité déclarée`, plus le mode
 * d'exploitation pour le seul bois export. Un même type ouvre donc jusqu'à
 * quatre lignes de barème selon le sens et l'assiette — c'est la règle de
 * l'unité payante qui tranche entre elles.
 *
 * L'ordre des cas est celui du document et sert à l'affichage : c'est la liste
 * que le consignataire déroule à la qualification. On ne le réordonne pas sans
 * y regarder à deux fois.
 *
 * **Trois types sont mono-sens** : le bois (16, 17) ne se facture qu'à
 * l'export, les autres emballages (18) qu'à l'import. La liste proposée se
 * filtre donc par le sens du dossier — un type sans ligne dans le sens courant
 * ne s'affiche pas, plutôt que de s'afficher à 0 F et d'être choisi par erreur.
 *
 * @see docs/BAREME-CDTS.md §Nomenclature des types de marchandise
 * @see docs/DECISIONS.md ADR-0044
 */
enum TypeMarchandise: string
{
    case Sacherie = 'sacherie';
    case VehiculeTourisme = 'vehicule_tourisme';
    case VehiculeUtilitaire = 'vua';
    case Conventionnel = 'conventionnel';
    case LiquideConteneurise = 'liquide_conteneurise';
    case VracLiquide = 'vrac_liquide';
    case DerivesHydrocarbures = 'derives_hydrocarbures';
    case VracSolide = 'vrac_solide';
    case DerivesMinerais = 'derives_minerais';
    case Conteneur20S = 'conteneur_20s';
    case Conteneur40S = 'conteneur_40s';
    case Conteneur20F = 'conteneur_20f';
    case Conteneur40F = 'conteneur_40f';
    case Conteneur45S = 'conteneur_45s';
    case Conteneur45F = 'conteneur_45f';
    case BoisConventionnel = 'bois_conventionnel';
    case BoisConteneurise = 'bois_conteneurise';
    case AutresEmballages = 'autres_emballages';
    case MineraisVracLiquide = 'minerais_vrac_liquide';

    /** Le libellé que l'agent a sous les yeux à la qualification. */
    public function label(): string
    {
        return match ($this) {
            self::Sacherie => 'Sacherie — sucre, farine, céréales',
            self::VehiculeTourisme => 'Véhicule de tourisme',
            self::VehiculeUtilitaire => 'Véhicule utilitaire et autres',
            self::Conventionnel => 'Autres marchandises en conventionnel',
            self::LiquideConteneurise => 'Liquide conteneurisé',
            self::VracLiquide => 'Vrac liquide',
            self::DerivesHydrocarbures => 'Produits dérivés des hydrocarbures',
            self::VracSolide => 'Vrac solide',
            self::DerivesMinerais => 'Produits dérivés des minerais',
            self::Conteneur20S => 'Conteneur 20′ sec',
            self::Conteneur40S => 'Conteneur 40′ sec',
            self::Conteneur20F => 'Conteneur 20′ réfrigéré',
            self::Conteneur40F => 'Conteneur 40′ réfrigéré',
            self::Conteneur45S => 'Conteneur 45′ sec',
            self::Conteneur45F => 'Conteneur 45′ réfrigéré',
            self::BoisConventionnel => 'Bois et produits dérivés en conventionnel',
            self::BoisConteneurise => 'Bois et produits dérivés conteneurisés',
            self::AutresEmballages => 'Autres emballages',
            self::MineraisVracLiquide => 'Minerais et vrac liquide',
        };
    }

    /**
     * Les sens où ce type se facture. Le bois n'existe qu'à l'export (un
     * contreplaqué importé tombe en « autres marchandises en conventionnel »),
     * les autres emballages qu'à l'import.
     *
     * @return list<SensTrafic>
     */
    public function sens(): array
    {
        return match ($this) {
            self::BoisConventionnel, self::BoisConteneurise => [SensTrafic::Export],
            self::AutresEmballages => [SensTrafic::Import],
            default => [SensTrafic::Export, SensTrafic::Import],
        };
    }

    public function existeEn(SensTrafic $sens): bool
    {
        return in_array($sens, $this->sens(), strict: true);
    }

    /**
     * Les types proposés à la qualification dans un sens donné, dans l'ordre
     * du document.
     *
     * @return list<self>
     */
    public static function pour(SensTrafic $sens): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (self $type): bool => $type->existeEn($sens),
        ));
    }

    /**
     * Ce type désigne-t-il une boîte, facturée au forfait ?
     *
     * Six types sur dix-neuf, et eux seuls, se facturent au conteneur. C'est la
     * frontière entre ce que la machine qualifie seule — la taille est dans le
     * XML — et ce qui relève du jugement.
     */
    public function estConteneur(): bool
    {
        return $this->taille() !== null;
    }

    /** La taille de la boîte en pieds — nulle si le type n'en désigne pas une. */
    public function taille(): ?int
    {
        return match ($this) {
            self::Conteneur20S, self::Conteneur20F => 20,
            self::Conteneur40S, self::Conteneur40F => 40,
            self::Conteneur45S, self::Conteneur45F => 45,
            default => null,
        };
    }

    /**
     * Le type conteneur correspondant à une taille et à un état.
     *
     * C'est toute la pré-qualification automatique : la taille vient du XML,
     * le froid se déduit de la description (MANIFESTE-XML.md — le profil
     * gabonais ne transmet jamais le code ISO frigo). Une taille inconnue rend
     * null : la ligne restera à qualifier plutôt que d'être devinée.
     */
    public static function conteneur(int $taille, bool $frigo): ?self
    {
        return match ([$taille, $frigo]) {
            [20, false] => self::Conteneur20S,
            [20, true] => self::Conteneur20F,
            [40, false] => self::Conteneur40S,
            [40, true] => self::Conteneur40F,
            [45, false] => self::Conteneur45S,
            [45, true] => self::Conteneur45F,
            default => null,
        };
    }

    /**
     * Le type d'une boîte, déduit de ce que le manifeste en dit.
     *
     * C'est toute la pré-qualification automatique, et elle s'arrête là : la
     * taille vient du fichier, le froid des mots de la description. Une taille
     * absente rend null — la ligne restera à qualifier plutôt que devinée.
     */
    public static function conteneurDepuis(?int $taille, ?string $description): ?self
    {
        return $taille === null
            ? null
            : self::conteneur($taille, self::sentLeFroid($description));
    }

    /**
     * La marchandise voyage-t-elle au froid ?
     *
     * ⚠ Cela ne se déduit PAS du type de conteneur : le profil gabonais ne
     * transmet que la taille (20 / 40 / 45), jamais le code ISO 6346 frigo. La
     * distinction se fait donc aux mots de la description — et l'écart tarifaire
     * est considérable : un 20' réfrigéré import coûte 28 652 F contre 16 373 F
     * pour un sec.
     *
     * Les motifs sont bornés par des frontières de mot : « RF » seul désigne un
     * reefer, mais « RFID » ou « SURF » ne disent rien du froid.
     *
     * @see docs/MANIFESTE-XML.md §Règles de codage (sec / réfrigéré)
     */
    public static function sentLeFroid(?string $description): bool
    {
        $motifs = [
            'FROZEN', 'REEFER', 'RF', 'CONGELE', 'CONGELÉ',
            'REFRIGERE', 'RÉFRIGÉRÉ', 'SURGELE', 'SURGELÉ', 'CHILLED',
        ];

        if (self::porte($description, $motifs, court: 3)) {
            return true;
        }

        // « -18C », « -18°C », « - 18 °C » : la température de consigne, qui ne
        // s'écrit jamais deux fois pareil d'un transporteur à l'autre.
        return preg_match('/-\s?\d{1,2}\s?°?\s?C\b/u', mb_strtoupper($description)) === 1;
    }

    /**
     * Le bois, quand la description le nomme — et il l'emporte sur la boîte.
     *
     * Le CGC l'a tranché le 2026-08-27 (ADR-0047, BAREME-CDTS §4) : **le bois
     * ne se facture JAMAIS au conteneur**, il se paie au mètre cube du
     * connaissement. Sur l'exemple du document — trois boîtes de 40′, 100 m³ en
     * tramping — le forfait donnerait 81 863 F là où le volume en réclame
     * 190 900. Ce test passe donc AVANT `conteneurDepuis()`, et la boîte de
     * grumes ne reçoit pas de type conteneur : la liquidation la bascule alors
     * sur l'assiette du connaissement, facturée une seule fois, ses jumelles
     * marquées « portées par le connaissement ».
     *
     * **Mono-sens** : l'appelant ne consulte ce test qu'à l'export. Un
     * contreplaqué importé tombe en « autres marchandises en conventionnel »,
     * et le lexique ne court donc aucun risque sur un manifeste d'import.
     */
    public static function boisDepuis(?string $description, bool $conteneurise): ?self
    {
        if (! self::sentLeBois($description)) {
            return null;
        }

        return $conteneurise ? self::BoisConteneurise : self::BoisConventionnel;
    }

    /**
     * La marchandise est-elle du bois ou un produit dérivé ?
     *
     * Deux familles de mots, et elles suffisent : le nom de l'essence, que le
     * chargeur écrit presque toujours, et la forme du produit. Mesuré sur les
     * 97 connaissements d'export réels (WG523R conteneurisé, GGH0426
     * conventionnel) : **91 détectés, et les 6 restants ne sont pas du bois** —
     * lingots de cuivre, échantillons de fer, ferro-silico-manganèse, un
     * déménagement de particulier, une description vide. Ni faux positif, ni
     * faux négatif.
     *
     * Le code SH du chapitre 44 a été essayé puis retiré : sur ce corpus il
     * n'attrape aucune ligne que les mots ne donnaient déjà, et l'export réel
     * ne le porte qu'une fois sur deux.
     *
     * ⚠ Les descriptions réelles arrivent collées, séparateurs mangés
     * (« AZOBE (LOPHIRA ALATA)HS CODE », « AZOBE-OKANLAMES ET PROFILES ») : les
     * motifs longs gardent donc leur fin libre, et seuls les courts se bornent
     * des deux côtés — « BOIS » ne doit pas attraper « BOISSONS ».
     *
     * @see docs/BAREME-CDTS.md §Arbitrages du CGC du 2026-08-27
     */
    public static function sentLeBois(?string $description): bool
    {
        $essences = [
            'OKOUME', 'AUCOUMEA', 'AZOBE', 'LOPHIRA', 'OKAN', 'CYLICODISCUS',
            'PADOUK', 'PTEROCARPUS', 'MOVINGUI', 'TALI', 'IROKO', 'DOUSSIE',
            'KEVAZINGO', 'BILINGA', 'NIANGON', 'OZIGO', 'AYOUS', 'SAPELLI',
            'SIPO', 'WENGE', 'ANDOUNG', 'DIBETOU', 'FRAMIRE', 'LIMBA', 'ILOMBA',
            'EMIEN', 'ABURA', 'MUKULUNGU', 'EKOP', 'ETIMOE', 'BERI',
        ];

        $formes = [
            'PLYWOOD', 'VENEER', 'SAWN TIMBER', 'SAWNWOOD', 'TIMBER', 'LUMBER',
            'LOGS', 'GRUMES', 'BOIS DEBITE', 'AVIVES', 'MOULURES',
            'LAMES ET PROFILES', 'PIQUETS', 'CONTREPLAQUE', 'PLACAGE',
            'DEROULAGE', 'SCIAGES', 'BILLES DE BOIS', 'BOIS', 'WOOD',
        ];

        return self::porte($description, [...$essences, ...$formes], court: 4);
    }

    /**
     * Ce que le système propose pour la part hors conteneur d'un connaissement
     * — null quand rien ne permet de le proposer sûrement (ADR-0052).
     *
     * Un seul arbitre, consulté à l'import comme à l'aperçu : le compte « à
     * qualifier » annoncé avant l'écriture doit être celui qu'on trouvera
     * après. Le bois passe en tête, puisqu'il l'emporte sur tout (ADR-0047).
     */
    public static function connaissementDepuis(
        ?string $description,
        SensTrafic $sens,
        bool $conteneurise,
        ?int $poidsKg,
        ?int $vehicules,
    ): ?self {
        return ($sens === SensTrafic::Export ? self::boisDepuis($description, $conteneurise) : null)
            ?? self::vehiculeDepuis($description, $poidsKg, $vehicules)
            ?? self::vracLiquideDepuis($description);
    }

    /**
     * Tourisme ou utilitaire — **par nature, jamais par poids** (GLOSSARY.md,
     * porteur du 2026-11-30).
     *
     * Tourisme : berline, SUV, citadine, pick-up, fourgon, minibus. Utilitaire :
     * bus entier, camion, engin de chantier ou de manutention — un
     * mini-compacteur de 1,5 t reste un engin. Le seuil de 5 t un temps évoqué
     * ne figure pas dans l'arrêté 00187 et a été abandonné.
     *
     * Ne se prononce que sur une ligne qui **parle de véhicules** (le mot, ou
     * des châssis listés) : sans ce contexte, « TRUCK TYRES » ferait d'un lot de
     * pneus un camion. Puis, dans l'ordre :
     *
     * 1. un engin nommé → utilitaire, quel que soit le poids ;
     * 2. un pick-up, fourgon ou minibus nommé → tourisme (« PICK UP TRUCK »
     *    ne doit pas tomber en camion) ;
     * 3. un camion ou un bus nommé → utilitaire ;
     * 4. sinon tourisme — à deux conditions. Le compte doit être connu, puisque
     *    le tourisme se facture à l'unité. Et le poids par châssis ne doit pas
     *    dépasser 3,5 t : ce n'est pas une règle de classement mais un
     *    garde-fou — un « VEHICLES ISUZU » de 8 t pièce est sans doute un
     *    camion, et l'on ne propose pas ce dont on doute.
     */
    public static function vehiculeDepuis(?string $description, ?int $poidsKg, ?int $vehicules): ?self
    {
        if ($vehicules === null && ! self::porte($description, ['VEHICLE', 'VEHICULE', 'VÉHICULE'], court: 0)) {
            return null;
        }

        $engins = [
            'CATERPILLAR', 'KOMATSU', 'ZOOMLION', 'LIEBHERR', 'XCMG', 'SANY', 'JCB', 'BOBCAT',
            'EXCAVAT', 'PELLE', 'GRUE', 'CRANE', 'LOADER', 'CHARGEUSE', 'BACKHOE',
            'TRACTOPELLE', 'BULLDOZER', 'NIVELEUSE', 'GRADER', 'COMPACT', 'FORKLIFT',
            'CHARIOT', 'TELESCOPIQUE', 'TÉLESCOPIQUE',
        ];

        if (self::porte($description, $engins, court: 4)
            || preg_match('/\bPC\s?\d{3}/u', mb_strtoupper((string) $description)) === 1) {
            return self::VehiculeUtilitaire;
        }

        if (self::porte($description, ['PICK UP', 'PICK-UP', 'PICKUP', 'MINIBUS', 'MINI BUS', 'FOURGON', 'VAN'], court: 4)) {
            return $vehicules === null ? null : self::VehiculeTourisme;
        }

        if (self::porte($description, ['CAMION', 'TRUCK', 'BUS', 'AUTOCAR', 'TRACTEUR', 'TRACTOR', 'REMORQUE', 'TRAILER', 'TIPPER'], court: 4)) {
            return self::VehiculeUtilitaire;
        }

        if ($vehicules === null || $vehicules === 0) {
            return null;
        }

        return $poidsKg !== null && $poidsKg / $vehicules > 3500 ? null : self::VehiculeTourisme;
    }

    /**
     * Un liquide en vrac — l'huile de palme d'un MT DOLPHIN, une mélasse.
     *
     * Il faut les deux mots, le vrac et le liquide : « IN BULK » seul peut
     * être un clinker. Et **jamais un hydrocarbure** : le CGC ne les facture
     * pas (ADR-0047 §3), et le bitume attend sa réponse (Q21) — ces lignes
     * restent à l'humain plutôt que de partir en vrac liquide facturé.
     */
    public static function vracLiquideDepuis(?string $description): ?self
    {
        $hydrocarbures = [
            'BITUM', 'GASOIL', 'GAS OIL', 'DIESEL', 'FUEL', 'ESSENCE', 'GASOLINE', 'PETROL',
            'PÉTROL', 'KEROSENE', 'KÉROSÈNE', 'JET A1', 'NAPHT', 'LPG', 'GPL', 'BUTANE',
            'PROPANE', 'HYDROCARBURE', 'CRUDE OIL',
        ];

        return self::porte($description, ['BULK', 'VRAC'], court: 4)
            && self::porte($description, ['OIL', 'HUILE', 'ACIDE', 'ACID', 'LIQUID', 'LIQUIDE', 'MOLASS', 'MELASSE', 'MÉLASSE'], court: 4)
            && ! self::porte($description, $hydrocarbures, court: 4)
            ? self::VracLiquide
            : null;
    }

    /**
     * La description porte-t-elle l'un de ces mots ?
     *
     * Le bornage est toute la subtilité, et il est asymétrique : tous les
     * motifs se bornent à gauche, seuls les courts (`court` caractères ou
     * moins) se bornent aussi à droite. Sans la borne droite, « RF » ferait
     * d'un conteneur de puces « RFID » un frigo et « BOIS » ferait du bois des
     * « BOISSONS » ; avec elle partout, on perdrait les pluriels et les formes
     * accordées (« CONGELES », « REFRIGEREE ») que les chargeurs écrivent sans
     * prévenir.
     *
     * @param  list<string>  $motifs
     */
    private static function porte(?string $description, array $motifs, int $court): bool
    {
        if ($description === null || trim($description) === '') {
            return false;
        }

        $texte = mb_strtoupper($description);

        foreach ($motifs as $motif) {
            $borne = mb_strlen($motif) <= $court ? '\b' : '';

            if (preg_match('/\b'.preg_quote($motif, '/').$borne.'/u', $texte) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Le tarif de ce type dépend-il du mode d'exploitation du navire ?
     *
     * Le bois export seul : une grume part ~13 % plus cher en tramping qu'en
     * ligne régulière. La valeur lue est celle de l'ESCALE, jamais celle du
     * navire (BAREME-CDTS.md §Notes de gestion).
     */
    public function suitLeModeDExploitation(): bool
    {
        return in_array($this, [self::BoisConventionnel, self::BoisConteneurise], strict: true);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $t): string => $t->value, self::cases());
    }
}
