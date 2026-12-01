@php($ssAppName = config('app.name', 'FuturaTextiles SS'))
@php($ssLogoUrl = rtrim((string) config('app.url'), '/').'/images/logo-white.png')
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#000000;">
    <tr>
        <td style="padding:16px 28px;text-align:left;">
            <img src="{{ $ssLogoUrl }}" alt="{{ $ssAppName }}" width="140" height="auto" style="display:block;margin:0;max-width:140px;height:auto;">
        </td>
    </tr>
</table>
