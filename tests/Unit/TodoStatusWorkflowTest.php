<?php

namespace Tests\Unit;

use App\Enums\TodoStatus;
use App\Models\Todo;
use App\Services\TodoStatusWorkflow;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TodoStatusWorkflowTest extends TestCase
{
    #[Test]
    public function options_for_lists_every_status(): void
    {
        $todo = new Todo([
            'user_id' => 1,
            'responsible_id' => 1,
            'status' => TodoStatus::Done,
        ]);

        $options = TodoStatusWorkflow::optionsFor($todo);

        foreach (TodoStatus::cases() as $status) {
            $this->assertArrayHasKey($status->value, $options);
        }
    }

    #[Test]
    public function can_jump_from_done_to_any_status(): void
    {
        $todo = new Todo([
            'user_id' => 1,
            'responsible_id' => 2,
            'status' => TodoStatus::Done,
        ]);

        foreach (TodoStatus::cases() as $status) {
            $this->assertTrue(
                TodoStatusWorkflow::canTransition($todo, TodoStatus::Done, $status),
                'Expected Done → '.$status->value,
            );
        }
    }

    #[Test]
    public function forward_from_done_still_null_for_stepper_button(): void
    {
        $todo = new Todo([
            'user_id' => 1,
            'responsible_id' => 1,
            'status' => TodoStatus::Done,
        ]);

        $this->assertNull(TodoStatusWorkflow::stepForward($todo, TodoStatus::Done));
        $this->assertSame(
            TodoStatus::InProgress,
            TodoStatusWorkflow::stepBack($todo, TodoStatus::Done),
        );
    }
}
