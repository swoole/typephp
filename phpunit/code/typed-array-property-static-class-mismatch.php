<?php
class TypedArrayPropertyExpectedUser {}
class TypedArrayPropertyOtherUser {}
class TypedArrayPropertyClassMismatchBox
{
    public std::list<TypedArrayPropertyExpectedUser> $users = [];
}
function typedArrayPropertyStaticClassMismatch(TypedArrayPropertyClassMismatchBox $box): void
{
    $box->users[] = new TypedArrayPropertyOtherUser();
}
