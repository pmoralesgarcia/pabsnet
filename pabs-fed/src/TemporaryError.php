<?php

namespace Fed;

/** A remote server could not be reached or answered 5xx. Worth trying again later. */
class TemporaryError extends \RuntimeException
{
}
