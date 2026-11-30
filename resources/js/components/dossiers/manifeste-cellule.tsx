import type { CSSProperties, ReactNode } from 'react';
import { useRef, useState } from 'react';
import type { CorrectionCellule } from './types';

/*
 * Une cellule du tableau de dépouillement qui se corrige d'un clic (ADR-0055).
 *
 * Au repos, elle montre sa valeur mise en forme ; un clic l'ouvre en saisie,
 * Entrée (ou un clic ailleurs) valide, Échap renonce. Une cellule corrigée
 * porte une pastille : son infobulle dit ce que disait le fichier, qui l'a
 * changé et quand — le XML reste la pièce probante, la trace ne se perd pas.
 */

type CelluleProps = {
    /** La valeur brute, telle qu'elle repart au serveur. */
    valeur: string | number | null;
    /** Ce que la cellule montre au repos — la valeur mise en forme. */
    children: ReactNode;
    /** Nul : la cellule ne se corrige pas (manifeste transmis, lecteur CGC). */
    onCorriger: ((valeur: string) => void) | null;
    /** Le nom du champ, pour l'infobulle et l'accessibilité. */
    libelle: string;
    correction?: CorrectionCellule;
    /** Le connaissement a été ajouté à la main : sa première valeur n'est pas celle d'un fichier. */
    ajoute?: boolean;
    numerique?: boolean;
    /** La valeur manque et la facture en dépend : la cellule le dit en orange. */
    obligatoire?: boolean;
    style?: CSSProperties;
};

const quand = (iso: string | null): string =>
    iso === null
        ? ''
        : ` le ${new Date(iso).toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' })}`;

export default function Cellule({
    valeur,
    children,
    onCorriger,
    libelle,
    correction,
    ajoute = false,
    numerique = false,
    obligatoire = false,
    style,
}: CelluleProps) {
    const [edition, setEdition] = useState(false);
    const [saisie, setSaisie] = useState('');
    // Échap démonte le champ : le blur qui peut suivre ne doit rien envoyer.
    const renonce = useRef(false);

    const ouvrir = () => {
        renonce.current = false;
        setSaisie(valeur === null ? '' : String(valeur));
        setEdition(true);
    };

    const valider = () => {
        setEdition(false);

        if (renonce.current || onCorriger === null) {
            return;
        }

        const propre = numerique
            ? saisie.replace(/\s/g, '').replace(',', '.')
            : saisie.trim();

        if (propre === (valeur === null ? '' : String(valeur))) {
            return;
        }

        onCorriger(propre);
    };

    if (edition) {
        return (
            <input
                autoFocus
                aria-label={libelle}
                inputMode={numerique ? 'decimal' : undefined}
                value={saisie}
                onChange={(e) => setSaisie(e.target.value)}
                onBlur={valider}
                onKeyDown={(e) => {
                    if (e.key === 'Enter') {
                        e.currentTarget.blur();
                    }

                    if (e.key === 'Escape') {
                        renonce.current = true;
                        setEdition(false);
                    }
                }}
                style={{
                    width: '100%',
                    minWidth: numerique ? 70 : 110,
                    padding: '2px 6px',
                    fontSize: 13,
                    textAlign: numerique ? 'right' : 'left',
                    border: '1px solid #1D3E9C',
                    borderRadius: 4,
                    boxShadow: '0 0 0 3px rgba(29,62,156,.12)',
                    outline: 'none',
                }}
            />
        );
    }

    const titre =
        correction !== undefined
            ? `Corrigé${correction.par ? ` par ${correction.par}` : ''}${quand(correction.le)} — valeur ${ajoute ? 'initiale' : 'du fichier'} : ${correction.origine ?? '(vide)'}`
            : onCorriger !== null
              ? `Cliquer pour corriger : ${libelle}`
              : undefined;

    return (
        <span
            role={onCorriger !== null ? 'button' : undefined}
            tabIndex={onCorriger !== null ? 0 : undefined}
            title={titre}
            onClick={onCorriger !== null ? ouvrir : undefined}
            onKeyDown={(e) => {
                if (onCorriger !== null && e.key === 'Enter') {
                    ouvrir();
                }
            }}
            style={{
                display: 'inline-flex',
                alignItems: 'center',
                gap: 5,
                maxWidth: '100%',
                cursor: onCorriger !== null ? 'text' : 'default',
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
