You have been invited to join {{ $merchantName }}.

To accept, authenticate with the invited email and POST to:
/v1/dashboard/merchants/{{ $merchantPublicId }}/invitations/{{ $invitationPublicId }}/accept

Request body:
{"token":"{{ $token }}"}
