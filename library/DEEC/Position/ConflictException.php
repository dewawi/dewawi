<?php

// A position change that would add a hard conflict to the document (e.g. option rules of a main position); the message is
// the translated explanation with the next step for the user.
class DEEC_Position_ConflictException extends RuntimeException
{
}
