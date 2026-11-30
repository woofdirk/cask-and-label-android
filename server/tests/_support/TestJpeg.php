<?php

namespace Tests\Support;

/** A tiny valid JPEG (from webweaver-api-core's tests), and a second one with other bytes. */
final class TestJpeg
{
    private const JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAAMCAgICAgMCAgIDAwMDBAYEBAQEBAgGBgUGCQgKCgkICQkKDA8MCgsOCwkJDRENDg8QEBEQCgwSExIQEw8QEBD/yQALCAABAAEBAREA/8wABgAQEAX/2gAIAQEAAD8A0s8g/9k=';

    public static function bytes(): string
    {
        return base64_decode(self::JPEG, true);
    }

    /** Another valid JPEG: the same image with a comment after the end marker, so its SHA-256 differs. */
    public static function other(): string
    {
        return self::bytes() . 'other';
    }
}
