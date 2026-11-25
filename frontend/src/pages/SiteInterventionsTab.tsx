import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { fetchInterventions, type InterventionItem } from '../api/client'
import { INTERVENTION_STATUS_LABELS, INTERVENTION_TYPE_LABELS } from '../domain/interventions/options'

const dateFormat = new Intl.DateTimeFormat('fr-FR', { dateStyle: 'short' })

export default function SiteInterventionsTab({ siteId }: { siteId: number }) {
  const [interventions, setInterventions] = useState<InterventionItem[] | null>(null)
  const [error, setError] = useState('')

  useEffect(() => {
    let active = true
    fetchInterventions({ siteId, archived: 'all' }).then((items) => {
      if (active) setInterventions(items)
    }).catch((err: unknown) => {
      if (active) setError(err instanceof Error ? err.message : 'Impossible de charger les interventions.')
    })
    return () => { active = false }
  }, [siteId])

  return (
    <section className="site-detail-section" aria-label="Interventions du site">
      <h3>Interventions du site</h3>
      {error && <p className="site-detail-error" role="alert">{error}</p>}
      {!interventions && !error && <p role="status">Chargement des interventions…</p>}
      {interventions?.length === 0 && <p className="site-detail-empty">Aucune intervention pour ce site.</p>}
      {!!interventions?.length && (
        <ul className="site-interventions-list">
          {interventions.map((item) => {
            const date = item.startedAt ?? item.createdAt
            return (
              <li key={item.id}>
                <Link to={`/interventions?siteId=${siteId}&interventionId=${item.id}`}>
                  <strong>{item.title}</strong>
                  <span>
                    {INTERVENTION_TYPE_LABELS[item.type] ?? item.type} · {INTERVENTION_STATUS_LABELS[item.statut] ?? item.statut}
                    {item.archived && ' · Archivée'}
                  </span>
                  <span>
                    <time dateTime={date}>{dateFormat.format(new Date(date))}</time>
                    {item.imprimante && ` · ${item.imprimante.modele}`}
                  </span>
                </Link>
              </li>
            )
          })}
        </ul>
      )}
    </section>
  )
}
