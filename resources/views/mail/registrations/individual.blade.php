<x-mail::message>
# New individual registration

A swimmer has just registered for **{{ $competition->name }}** through the online registration form.

<x-mail::table>
| | |
|:--|:--|
| **Competition** | {{ $competition->name }} |
| **Swimmer** | {{ $participant->first_name }} {{ $participant->last_name }} |
| **Birthday** | {{ $participant->birthdate->format('F j, Y') }} |
| **Date registered** | {{ $participant->created_at->format('F j, Y g:i A') }} |
</x-mail::table>

The swimmer has been entered as Unattached in the events they selected. Please review the entry before the registration deadline of {{ $competition->registration_deadline->format('F j, Y') }}.

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
