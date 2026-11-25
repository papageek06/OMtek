import { useEffect, useState, type FormEvent } from 'react'
import { fetchOperationNotificationSettings, saveOperationNotificationSettings } from '../../api/client'

export default function OperationNotificationsTab() {
  const [recipient, setRecipient] = useState('')
  const [cc, setCc] = useState('')
  const [loaded, setLoaded] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')

  useEffect(() => {
    const controller = new AbortController()
    fetchOperationNotificationSettings(controller.signal)
      .then((settings) => {
        setRecipient(settings.recipient)
        setCc(settings.cc.join(', '))
        setLoaded(true)
      })
      .catch((err: Error) => {
        if (!controller.signal.aborted) setError(err.message)
      })
    return () => controller.abort()
  }, [])

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setBusy(true)
    setError('')
    setMessage('')
    try {
      const saved = await saveOperationNotificationSettings({
        recipient: recipient.trim(),
        cc: cc.split(',').map((email) => email.trim()).filter(Boolean),
      })
      setRecipient(saved.recipient)
      setCc(saved.cc.join(', '))
      setMessage('Paramètres enregistrés.')
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Impossible d’enregistrer les paramètres.')
    } finally {
      setBusy(false)
    }
  }

  if (!loaded) {
    return error ? <p role="alert">{error}</p> : <p role="status">Chargement des paramètres…</p>
  }

  return (
    <form className="operation-notification-settings" onSubmit={submit}>
      <p>Ces adresses reçoivent les e-mails automatiques d’intervention, de mise à jour du stock et de livraison.</p>
      <label>
        Adresse principale
        <input type="email" value={recipient} onChange={(event) => setRecipient(event.target.value)} disabled={busy} />
      </label>
      <label>
        Adresses en copie (CC)
        <input
          type="email"
          multiple
          value={cc}
          onChange={(event) => setCc(event.target.value)}
          aria-describedby="operation-notification-cc-help"
          disabled={busy}
        />
      </label>
      <small id="operation-notification-cc-help">Séparez les adresses par des virgules.</small>
      <button type="submit" disabled={busy}>{busy ? 'Enregistrement…' : 'Enregistrer'}</button>
      {error && <p role="alert">{error}</p>}
      {message && <p role="status">{message}</p>}
    </form>
  )
}
