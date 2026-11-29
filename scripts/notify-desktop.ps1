param(
    [Parameter(Mandatory = $true)][string]$Message,
    [string]$Title = 'Frabrilike build'
)

# Shows a Windows desktop (toast) notification. Never put secrets in $Message.
try {
    [Windows.UI.Notifications.ToastNotificationManager, Windows.UI.Notifications, ContentType = WindowsRuntime] | Out-Null
    $template = [Windows.UI.Notifications.ToastNotificationManager]::GetTemplateContent([Windows.UI.Notifications.ToastTemplateType]::ToastText02)
    $text = $template.GetElementsByTagName('text')
    $text.Item(0).AppendChild($template.CreateTextNode($Title)) | Out-Null
    $text.Item(1).AppendChild($template.CreateTextNode($Message)) | Out-Null
    $appId = '{1AC14E77-02E7-4E5D-B744-2EB1AE5198B7}\WindowsPowerShell\v1.0\powershell.exe'
    $toast = [Windows.UI.Notifications.ToastNotification]::new($template)
    [Windows.UI.Notifications.ToastNotificationManager]::CreateToastNotifier($appId).Show($toast)
} catch {
    Write-Warning "Desktop notification failed: $($_.Exception.Message)"
}
exit 0
