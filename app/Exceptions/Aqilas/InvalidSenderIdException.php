<?php

namespace App\Exceptions\Aqilas;

/** Sender ID refusé par AQILAS (invalide, pas encore validé, déjà utilisé ou non autorisé) */
class InvalidSenderIdException extends AqilasException
{
}
