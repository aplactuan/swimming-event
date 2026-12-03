<x-mail::message>
# New team registration

**{{ $team->name }}** has registered {{ $participants->count() }} {{ Str::plural('swimmer', $participants->count()) }} for **{{ $competition->name }}**.

<x-mail::table>
| # | Swimmer | Birthday |
|:--|:--|:--|
@foreach ($participants as $participant)
| {{ $loop->iteration }} | {{ $participant->last_name }}, {{ $participant->first_name }} | {{ $participant->birthdate->format('F j, Y') }} |
@endforeach
</x-mail::table>

Each swimmer has been entered in the events selected on the form. Please review the entries before the registration deadline of {{ $competition->registration_deadline->format('F j, Y') }}.

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
