import type { CSSProperties, ReactNode } from 'react';
import type { CorrectionCellule } from './types';

/*
 * Une cellule du tableau de dépouillement (ADR-0055).
 *
 * Elle ne se saisit pas : la ligne entière s'ouvre dans sa fiche. Mais une
 * cellule corrigée porte une pastille dont l'infobulle dit ce que disait le
 * fichier, qui l'a changé et quand — le XML reste la pièce probante, la trace
 * se lit sans ouvrir la fiche.
 */

type CelluleProps = {
    /** Ce que la cellule montre — la valeur mise en forme. */
    children: ReactNode;
    /** Le champ affiché : la fiche s'ouvre le curseur dedans. */
    champ: string;
    correction?: CorrectionCellule;
    /** Le connaissement a été ajouté à la main : sa première valeur n'est pas celle d'un fichier. */
    ajoute?: boolean;
    /** La valeur manque et la facture en dépend : la cellule le dit en orange. */
    obligatoire?: boolean;
    style?: CSSProperties;
};

const quand = (iso: string | null): string =>
    iso === null
        ? ''
        : ` le ${new Date(iso).toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' })}`;

/** « Corrigé par X le … — valeur du fichier : … » */
export const traceDeCorrection = (
    correction: CorrectionCellule,
    ajoute: boolean,
): string =>
    `Corrigé${correction.par ? ` par ${correction.par}` : ''}${quand(correction.le)} — valeur ${ajoute ? 'initiale' : 'du fichier'} : ${correction.origine ?? '(vide)'}`;

export default function Cellule({
    children,
    champ,
    correction,
    ajoute = false,
    obligatoire = false,
    style,
}: CelluleProps) {
    return (
        <span
            data-champ={champ}
            title={
                correction !== undefined
                    ? traceDeCorrection(correction, ajoute)
                    : undefined
            }
            style={{
                display: 'inline-flex',
                alignItems: 'center',
                gap: 5,
                maxWidth: '100%',
                ...(obligatoire
                    ? {
                          padding: '1px 8px',
                          border: '1px solid #E8A33D',
                          background: '#FFF8EC',
                          borderRadius: 4,
                          color: '#B26200',
                      }
                    : {}),
                ...style,
            }}
        >
            <span
                style={{
                    overflow: 'hidden',
                    textOverflow: 'ellipsis',
                    whiteSpace: 'nowrap',
                }}
            >
                {children}
            </span>
            {correction !== undefined ? (
                <span
                    aria-label="Corrigé"
                    style={{
                        width: 7,
                        height: 7,
                        flex: 'none',
                        borderRadius: '50%',
                        background: '#E8A33D',
                        boxShadow: '0 0 0 2px rgba(232,163,61,.2)',
                    }}
                />
            ) : null}
        </span>
    );
}
