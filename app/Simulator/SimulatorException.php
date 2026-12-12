<?php

namespace App\Simulator;

use RuntimeException;

/**
 * Something a person cannot do in the simulated Telegram; shown in the simulator.
 */
final class SimulatorException extends RuntimeException {}
