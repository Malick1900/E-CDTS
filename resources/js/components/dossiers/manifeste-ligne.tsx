import { router } from '@inertiajs/react';
import type { CSSProperties } from 'react';
import { useEffect, useState } from 'react';
import { traceDeCorrection } from './manifeste-cellule';
import {
    CHAMP,
    ERREUR,
    ETIQUETTE,
    GRILLE,
    SECTION,
} from './manifeste-connaissement';
import type { LigneManifeste, TypeRef } from './types';
import { formatFCFA } from './types';

/*
 * La fiche d'une ligne d'un manifeste importé (ADR-0055).
 *
 * Un clic sur la ligne l'ouvre : tous ses champs, libellés en clair, se
 * corrigent ici et s'enregistrent d'un geste — sauf le montant, qui se
 * recalcule. Seul ce qui a changé repart au serveur, qui le trace face au
 * fichier : la valeur du XML reste lisible sous chaque champ corrigé.
 *
 * Poids, volume et colis appartiennent au connaissement, pas à la boîte : la
 * fiche le dit, puisqu'on les corrige depuis la ligne d'un conteneur.
 */

type LigneProps = {
    /** L'URL de l'écran du manifeste, racine des dépôts. */
    url: string;
    ligne: LigneManifeste;
    types: TypeRef[];
    /** Le champ cliqué dans le tableau : la fiche s'ouvre le curseur dedans. */
    champ: string | null;
    /**
     * Ouverte depuis l'en-tête d'un connaissement à plusieurs lignes : la
     * fiche corrige le BL, sans boîte ; son montant est celui du BL entier.
     */
    entete?: boolean;
    onFermer: () => void;
};

const NUMERIQUES = new Set([
    'poids_brut_kg',
    'volume_m3',
    'colis',
    'vehicules',
]);

const enTexte = (v: string | number | null): string =>
    v === null ? '' : String(v);

/** Ce qui repart au serveur : sans blancs de bord, la virgule en point. */
const propre = (cle: string, v: string): string =>
    NUMERIQUES.has(cle) ? v.replace(/\s/g, '').replace(',', '.') : v.trim();

const BOUTON: CSSProperties = {
    height: 34,
    padding: '0 16px',
    border: '1px solid #D8DEE9',
    borderRadius: 6,
    background: '#fff',
    color: '#3A4356',
    fontSize: 13,
    fontWeight: 700,
    cursor: 'pointer',
};

export default function ManifesteLigne({
    url,
    ligne,
    types,
    champ,
    entete = false,
    onFermer,
}: LigneProps) {
    const boite =
        !entete && ligne.cle.startsWith('c:')
            ? Number(ligne.cle.slice(2))
            : null;
    // Le compte des châssis ne parle qu'à une part hors conteneur.
    const horsConteneur = !entete && ligne.cle.startsWith('v:');

    const [depart] = useState<Record<string, string>>(() => ({
        reference: ligne.bl,
        port_chargement: enTexte(ligne.portChargement),
        port_dechargement: enTexte(ligne.portDechargement),
        expediteur: enTexte(ligne.expediteur),
        destinataire: enTexte(ligne.destinataire),
        description: enTexte(ligne.description),
        poids_brut_kg: enTexte(ligne.assiettes.poidsKg),
        volume_m3: enTexte(ligne.assiettes.volumeM3),
        colis: enTexte(ligne.assiettes.colis),
        vehicules: enTexte(ligne.assiettes.vehicules),
        'conteneur.reference': enTexte(ligne.conteneur),
        'conteneur.taille': enTexte(ligne.taille),
    }));
    const [valeurs, setValeurs] = useState(depart);
    const [erreurs, setErreurs] = useState<Record<string, string>>({});
    const [envoi, setEnvoi] = useState(false);
    const [retrait, setRetrait] = useState(false);

    const changes = Object.keys(depart).filter(
        (cle) => propre(cle, valeurs[cle]) !== propre(cle, depart[cle]),
    );

    // Échap referme, comme partout ailleurs dans l'écran.
    useEffect(() => {
        const touche = (e: KeyboardEvent) => {
            if (e.key === 'Escape') {
                onFermer();
            }
        };

        window.addEventListener('keydown', touche);

        return () => window.removeEventListener('keydown', touche);
    }, [onFermer]);

    const enregistrer = () => {
        const connaissement: Record<string, string | null> = {};
        const conteneur: Record<string, string | null> = {};

        for (const cle of changes) {
            const v = propre(cle, valeurs[cle]);

            if (cle.startsWith('conteneur.')) {
                conteneur[cle.slice('conteneur.'.length)] = v === '' ? null : v;
            } else {
                connaissement[cle] = v === '' ? null : v;
            }
        }

        router.patch(
            `${url}/connaissements/${ligne.blId}/ligne`,
            {
                ...(Object.keys(connaissement).length > 0
                    ? { connaissement }
                    : {}),
                ...(boite !== null && Object.keys(conteneur).length > 0
                    ? { conteneur: { id: boite, ...conteneur } }
                    : {}),
            },
            {
                preserveState: true,
                preserveScroll: true,
                onStart: () => setEnvoi(true),
                onFinish: () => setEnvoi(false),
                onError: (e) => setErreurs(e),
                onSuccess: onFermer,
            },
        );
    };

    const supprimer = () =>
        router.delete(`${url}/connaissements/${ligne.blId}`, {
            preserveScroll: true,
            onSuccess: onFermer,
        });

    /** L'erreur du serveur rangée sous son champ. */
    const erreur = (cle: string): string | undefined =>
        erreurs[cle.startsWith('conteneur.') ? cle : `connaissement.${cle}`];

    // Ce que la validation refuse sans viser un champ de la fiche.
    const generales = Object.entries(erreurs)
        .filter(
            ([cle]) =>
                cle === 'connaissement' ||
                cle === 'conteneur' ||
                cle === 'conteneur.id',
        )
        .map(([, message]) => message);

    /** Un champ libellé, avec la trace du fichier et l'erreur éventuelle. */
    const champSaisi = (
        cle: string,
        label: string,
        options: {
            suffixe?: string;
            indice?: string | null;
            obligatoire?: string | null;
        } = {},
    ) => {
        const correction = ligne.corrections[cle];
        const id = `fiche-${cle.replace('.', '-')}`;
        const numerique = NUMERIQUES.has(cle);

        return (
            <div>
                <label style={ETIQUETTE} htmlFor={id}>
                    {label}
                    {options.suffixe ? (
                        <span style={{ color: '#8A93A6' }}>
                            {' '}
                            ({options.suffixe})
                        </span>
                    ) : null}
                </label>
                {cle === 'conteneur.taille' ? (
                    <select
                        id={id}
                        autoFocus={champ === cle}
                        value={valeurs[cle]}
                        onChange={(e) =>
                            setValeurs({ ...valeurs, [cle]: e.target.value })
                        }
                        style={CHAMP}
                    >
                        <option value="">—</option>
                        {['20', '40', '45'].map((t) => (
                            <option key={t} value={t}>
                                {t} pieds
                            </option>
                        ))}
                    </select>
                ) : cle === 'description' ? (
                    <textarea
                        id={id}
                        autoFocus={champ === cle}
                        rows={3}
                        maxLength={2000}
                        value={valeurs[cle]}
                        onChange={(e) =>
                            setValeurs({ ...valeurs, [cle]: e.target.value })
                        }
                        style={{
                            ...CHAMP,
                            height: 'auto',
                            padding: '8px 10px',
                            resize: 'vertical',
                            fontFamily: 'inherit',
                        }}
                    />
                ) : (
                    <input
                        id={id}
                        type="text"
                        autoFocus={champ === cle}
                        inputMode={numerique ? 'decimal' : undefined}
                        value={valeurs[cle]}
                        placeholder="—"
                        onChange={(e) =>
                            setValeurs({ ...valeurs, [cle]: e.target.value })
                        }
                        style={{
                            ...CHAMP,
                            ...(numerique
                                ? {
                                      textAlign: 'right',
                                      fontVariantNumeric: 'tabular-nums',
                                  }
                                : {}),
                            ...(options.obligatoire
                                ? {
                                      borderColor: '#E8A33D',
                                      background: '#FFF8EC',
                                  }
                                : {}),
                        }}
                    />
                )}
                {options.obligatoire ? (
                    <span style={{ ...ERREUR, color: '#B26200' }}>
                        {options.obligatoire}
                    </span>
                ) : null}
                {options.indice ? (
                    <span style={{ ...ERREUR, color: '#8A93A6' }}>
                        {options.indice}
                    </span>
                ) : null}
                {correction !== undefined ? (
                    <span style={{ ...ERREUR, color: '#B26200' }}>
                        {traceDeCorrection(correction, ligne.ajoute)}
                    </span>
                ) : null}
                {erreur(cle) ? <span style={ERREUR}>{erreur(cle)}</span> : null}
            </div>
        );
    };

    const categorie = types.find((t) => t.value === ligne.type)?.label;

    return (
        <div
            role="dialog"
            aria-modal="true"
            aria-label={`Fiche de la ligne ${ligne.numero}`}
            style={{
                position: 'fixed',
                inset: 0,
                zIndex: 60,
                background: 'rgba(20,44,115,.34)',
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'center',
                padding: 24,
            }}
            onClick={(e) => {
                if (e.target === e.currentTarget) {
                    onFermer();
                }
            }}
        >
            <div
                style={{
                    background: '#FFFFFF',
                    borderRadius: 10,
                    boxShadow: '0 12px 40px rgba(20,44,115,.24)',
                    width: 'min(860px, 100%)',
                    maxHeight: '100%',
                    display: 'flex',
                    flexDirection: 'column',
                    overflow: 'hidden',
                }}
            >
                <div
                    style={{
                        padding: '14px 20px',
                        borderBottom: '1px solid #D8DEE9',
                        display: 'flex',
                        alignItems: 'flex-start',
                        gap: 12,
                        flex: 'none',
                    }}
                >
                    <div>
                        <h3
                            style={{
                                margin: 0,
                                fontSize: 15,
                                fontWeight: 800,
                                color: '#1A1F2E',
                            }}
                        >
                            {entete
                                ? `Connaissement ${ligne.bl}`
                                : `Ligne ${ligne.numero} — connaissement ${ligne.bl}`}
                            {ligne.conteneur
                                ? ` · conteneur ${ligne.conteneur}`
                                : ''}
                        </h3>
                        <div
                            style={{
                                marginTop: 4,
                                fontSize: 12.5,
                                color: '#5A6478',
                            }}
                        >
                            {entete ? null : (
                                <>
                                    Catégorie :{' '}
                                    <strong
                                        style={{
                                            color: categorie
                                                ? '#1A1F2E'
                                                : '#C0392B',
                                        }}
                                    >
                                        {categorie ?? 'à qualifier'}
                                    </strong>
                                    {' · '}
                                </>
                            )}
                            Montant{entete ? ' du connaissement' : ''} :{' '}
                            <strong style={{ color: '#1A1F2E' }}>
                                {ligne.montant === null
                                    ? '—'
                                    : formatFCFA(ligne.montant)}
                            </strong>{' '}
                            <span style={{ color: '#8A93A6' }}>
                                (recalculé à l’enregistrement)
                            </span>
                        </div>
                    </div>
                    <button
                        type="button"
                        onClick={onFermer}
                        aria-label="Fermer"
                        style={{
                            marginLeft: 'auto',
                            border: 'none',
                            background: 'none',
                            color: '#8A93A6',
                            fontSize: 20,
                            lineHeight: 1,
                            cursor: 'pointer',
                            padding: 4,
                        }}
                    >
                        ×
                    </button>
                </div>

                <div
                    style={{
                        padding: '16px 20px',
                        overflow: 'auto',
                        display: 'flex',
                        flexDirection: 'column',
                        gap: 14,
                    }}
                >
                    <div style={SECTION}>Connaissement</div>
                    <div style={GRILLE('1fr 1fr 1fr')}>
                        {champSaisi('reference', 'N° de connaissement')}
                        {champSaisi('port_chargement', 'Port de chargement', {
                            suffixe: 'UN/LOCODE',
                            indice:
                                valeurs.port_chargement ===
                                depart.port_chargement
                                    ? ligne.portChargementNom
                                    : null,
                        })}
                        {champSaisi(
                            'port_dechargement',
                            'Port de déchargement',
                            {
                                suffixe: 'UN/LOCODE',
                                indice:
                                    valeurs.port_dechargement ===
                                    depart.port_dechargement
                                        ? ligne.portDechargementNom
                                        : null,
                            },
                        )}
                    </div>
                    <div style={GRILLE('1fr 1fr')}>
                        {champSaisi('expediteur', 'Expéditeur')}
                        {champSaisi('destinataire', 'Destinataire')}
                    </div>
                    {champSaisi('description', 'Désignation de la marchandise')}

                    {boite !== null ? (
                        <>
                            <div style={SECTION}>Conteneur</div>
                            <div style={GRILLE('2fr 1fr')}>
                                {champSaisi(
                                    'conteneur.reference',
                                    'N° de conteneur',
                                )}
                                {champSaisi('conteneur.taille', 'Taille')}
                            </div>
                        </>
                    ) : null}

                    <div style={SECTION}>Quantités du connaissement</div>
                    <div
                        style={GRILLE(
                            horsConteneur ? '1fr 1fr 1fr 1fr' : '1fr 1fr 1fr',
                        )}
                    >
                        {champSaisi('poids_brut_kg', 'Poids brut', {
                            suffixe: 'kg',
                        })}
                        {champSaisi('volume_m3', 'Volume', {
                            suffixe: 'm³',
                            // Le bois sans volume n'a pas de montant.
                            obligatoire:
                                ligne.volumeManquant && ligne.montant === null
                                    ? 'Requis : cette marchandise se facture au mètre cube.'
                                    : null,
                        })}
                        {champSaisi('colis', 'Colis')}
                        {horsConteneur
                            ? champSaisi('vehicules', 'Véhicules', {
                                  suffixe: 'châssis',
                              })
                            : null}
                    </div>
                    {boite !== null ? (
                        <p
                            style={{
                                margin: 0,
                                fontSize: 12,
                                color: '#5A6478',
                                lineHeight: 1.5,
                            }}
                        >
                            Ces quantités valent pour tout le connaissement{' '}
                            {ligne.bl}, pas pour la seule boîte{' '}
                            {ligne.conteneur}.
                        </p>
                    ) : null}

                    {generales.map((message) => (
                        <span key={message} style={ERREUR}>
                            {message}
                        </span>
                    ))}
                </div>

                <div
                    style={{
                        padding: '12px 20px',
                        borderTop: '1px solid #D8DEE9',
                        display: 'flex',
                        alignItems: 'center',
                        gap: 10,
                        background: '#FBFCFE',
                        flex: 'none',
                    }}
                >
                    {retrait ? (
                        <span
                            style={{
                                display: 'inline-flex',
                                alignItems: 'center',
                                gap: 8,
                                marginRight: 'auto',
                                fontSize: 12,
                                fontWeight: 700,
                                color: '#B3261E',
                            }}
                        >
                            Supprimer le connaissement {ligne.bl} et ses
                            boîtes&nbsp;?
                            <button
                                type="button"
                                onClick={supprimer}
                                style={{
                                    ...BOUTON,
                                    height: 32,
                                    padding: '0 13px',
                                    borderColor: '#E4C4C1',
                                    background: '#FDF0EF',
                                    color: '#B3261E',
                                    fontSize: 12.5,
                                }}
                            >
                                Confirmer
                            </button>
                            <button
                                type="button"
                                onClick={() => setRetrait(false)}
                                style={{
                                    ...BOUTON,
                                    height: 32,
                                    padding: '0 13px',
                                    fontSize: 12.5,
                                }}
                            >
                                Non
                            </button>
                        </span>
                    ) : (
                        <>
                            <button
                                type="button"
                                onClick={() => setRetrait(true)}
                                style={{
                                    ...BOUTON,
                                    borderColor: '#E4C4C1',
                                    color: '#B3261E',
                                }}
                            >
                                Supprimer le connaissement
                            </button>
                            <span
                                style={{
                                    marginRight: 'auto',
                                    fontSize: 11.5,
                                    color: '#8A93A6',
                                }}
                            >
                                Chaque modification reste tracée face au fichier
                                XML.
                            </span>
                        </>
                    )}

                    <button type="button" onClick={onFermer} style={BOUTON}>
                        Annuler
                    </button>
                    <button
                        type="button"
                        onClick={enregistrer}
                        disabled={envoi || changes.length === 0}
                        style={{
                            ...BOUTON,
                            padding: '0 18px',
                            border: 'none',
                            background:
                                envoi || changes.length === 0
                                    ? '#E4E8F0'
                                    : '#1D3E9C',
                            color:
                                envoi || changes.length === 0
                                    ? '#98A2B4'
                                    : '#FFFFFF',
                            cursor:
                                envoi || changes.length === 0
                                    ? 'not-allowed'
                                    : 'pointer',
                        }}
                    >
                        Enregistrer
                    </button>
                </div>
            </div>
        </div>
    );
}
