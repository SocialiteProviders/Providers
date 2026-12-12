<?php

namespace SocialiteProviders\Microsoft;

/**
 * The profile photo sizes of the Microsoft Graph API.
 *
 * @see https://learn.microsoft.com/en-us/graph/api/profilephoto-get
 */
enum MicrosoftAvatarSize: string
{
    case Size48 = '48x48';
    case Size64 = '64x64';
    case Size96 = '96x96';
    case Size120 = '120x120';
    case Size240 = '240x240';
    case Size360 = '360x360';
    case Size432 = '432x432';
    case Size504 = '504x504';
    case Size648 = '648x648';
}
