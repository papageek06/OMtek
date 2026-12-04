import { useState, type FormEvent } from 'react'
import { downloadSitePrinterReport, type Imprimante } from '../api/client'

interface Props {
  siteId: number
  printers: Imprimante[]
}

export default function SitePrinterReportDownload({ siteId, printers }: Props) {
  const [printerId, setPrinterId] = useState('')
  const [downloading, setDownloading] = useState(false)
  const [error, setError] = useState('')
  const selectedPrinter = printers.find((printer) => String(printer.id) === printerId)

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (!selectedPrinter || downloading) return

    setDownloading(true)
    setError('')
    try {
      await downloadSitePrinterReport(siteId, selectedPrinter.id)
    } catch (error) {
      setError(error instanceof Error ? error.message : 'Impossible de télécharger le rapport de l’imprimante.')
    } finally {
      setDownloading(false)
    }
  }

  return (
    <section className="site-detail-section" aria-labelledby="site-printer-report-title">
      <h3 id="site-printer-report-title">Rapport d’imprimante</h3>
      {printers.length === 0 ? (
        <p className="site-detail-section-desc">Aucune imprimante active sur ce site.</p>
      ) : (
        <form className="site-printer-report__form" onSubmit={handleSubmit} aria-busy={downloading}>
          <label>
            Imprimante
            <select
              value={selectedPrinter ? printerId : ''}
              onChange={(event) => {
                setPrinterId(event.target.value)
                setError('')
              }}
              disabled={downloading}
              required
            >
              <option value="">Choisir une imprimante</option>
              {printers.map((printer) => (
                <option key={printer.id} value={printer.id}>
                  {[printer.numeroSerie, printer.modele].filter(Boolean).join(' · ') || `Imprimante n°${printer.id}`}
                </option>
              ))}
            </select>
          </label>
          <button type="submit" disabled={!selectedPrinter || downloading}>Télécharger le PDF</button>
        </form>
      )}
      {downloading && <p role="status">Génération du rapport…</p>}
      {error && <p role="alert">{error}</p>}
    </section>
  )
}
